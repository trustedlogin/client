<?php
/**
 * Agent parts of the Grant Support Access page.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Client;
use TrustedLogin\Endpoint;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the agent request panel and the shared access list on the SDK's
 * Grant Support Access page, and handles the agent form posts from it.
 */
final class Screen {

	const INACTIVITY = array( 3600, 14400, 28800, 86400, 259200 );

	const LEGACY_PAGE_PREFIX = 'trustedlogin-agent-';

	/** Agent grants on one page of the access list. */
	const GRANTS_PER_PAGE = 20;

	/** Names of options that stay visible below a label. */
	const NAMES_SHOWN = 3;

	/**
	 * Opens the agent box and adds its fields to the request of the Grant
	 * button. "Allow AI agent access" sends a request of its own, which
	 * {@see \TrustedLogin\Ajax::ajax_allow_agent()} answers.
	 */
	const SCRIPT = <<<'JS'
function ( $, ns ) {
	'use strict';

	var $box     = $( '.tl-agent-option[data-tl-namespace="' + ns + '"]' ).first();
	var $toggle  = $box.find( 'input[name="tl_agent[enabled]"]' );
	var $details = $box.find( '.tl-agent-option__details' );

	function sync() {
		var ticked = $toggle.prop( 'checked' );

		$details.prop( 'hidden', ! ticked );
		$toggle.attr( 'aria-expanded', ticked ? 'true' : 'false' );
	}

	function say( text ) {
		$box.find( '.tl-agent-option__status' ).text( text );
	}

	function operations() {
		return $box.find( 'input[name="tl_agent[operations][]"]:checked' ).map( function () {
			return this.value;
		} ).get();
	}

	// Why the ticked actions can't be sent. The site checks this too.
	function problem() {
		var names = operations();
		var sizes = $box.data( 'sizes' );
		var size  = 0;

		names.forEach( function ( name ) {
			size += sizes[ name ];
		} );

		if ( size > $box.data( 'room' ) ) {
			return $box.attr( 'data-too-large' );
		}

		return names.length ? '' : $box.attr( 'data-choose' );
	}

	function fields() {
		return {
			tl_agent: {
				enabled: 1,
				operations: operations(),
				inactivity: $box.find( 'select[name="tl_agent[inactivity]"]' ).val()
			},
			_wp_http_referer: window.location.pathname + window.location.search
		};
	}

	function allow( $button ) {
		$button.prop( 'disabled', true );
		say( $box.attr( 'data-busy' ) );

		$.ajax( {
			url: $box.attr( 'data-ajaxurl' ),
			type: 'POST',
			dataType: 'json',
			timeout: 60000,
			data: $.extend( { action: 'tl_' + ns + '_allow_agent', _nonce: $box.attr( 'data-nonce' ) }, fields() )
		} ).done( function ( response ) {
			if ( response && response.success ) {
				window.location.href = $box.attr( 'data-page' );
				return;
			}
			fail( response );
		} ).fail( function ( request ) {
			fail( request.responseJSON );
		} );

		function fail( response ) {
			$button.prop( 'disabled', false );
			say( response && response.data && response.data.message ? response.data.message : $box.attr( 'data-failed' ) );
		}
	}

	$toggle.on( 'change', sync );
	sync();

	$( document ).on( 'click', '.tl-agent-' + ns + ' .tl-agent-code__copy', function () {
		var $code = $( this ).closest( '.tl-agent-code' );

		$code.find( '.tl-agent-code__field' ).trigger( 'select' );
		document.execCommand( 'copy' );
		$code.find( '[role="status"]' ).text( $( this ).attr( 'data-copied' ) );
	} );

	// The message can ask for an action to be ticked or unticked.
	$box.on( 'change', 'input[name="tl_agent[operations][]"]', function () {
		say( '' );
	} );

	// Runs before the click handler of trustedlogin.js, so it can stop a click.
	document.addEventListener( 'click', function ( event ) {
		var $button  = $( event.target ).closest( '.tl-agent-allow, .button-trustedlogin-' + ns );
		var is_allow = $button.hasClass( 'tl-agent-allow' );

		if ( ! $button.length || ( is_allow && ! $.contains( $box[ 0 ], $button[ 0 ] ) ) || ! $toggle.prop( 'checked' ) ) {
			return;
		}

		var text = problem();

		if ( text ) {
			event.preventDefault();
			event.stopImmediatePropagation();
			say( text );
			$box.find( 'input[name="tl_agent[operations][]"]' ).first().trigger( 'focus' );
			return;
		}

		say( '' );

		if ( is_allow ) {
			allow( $button );
		}
	}, true );

	$.ajaxPrefilter( function ( options, original ) {
		if ( original.data && 'tl_' + ns + '_gen_support' === original.data.action && $toggle.prop( 'checked' ) ) {
			options.data += '&' + $.param( fields() );
		}
	} );
}
JS;

	/**
	 * Module.
	 *
	 * @var Agent
	 */
	private $agent;

	/**
	 * Call log of a grant.
	 *
	 * @var CallLog
	 */
	private $log;

	/**
	 * Whether prepare() ran in this request.
	 *
	 * @var bool
	 */
	private $prepared = false;

	/**
	 * The form that shows the agent parts in this request.
	 *
	 * @var object|null
	 */
	private $form = null;

	/**
	 * Constructor.
	 *
	 * @param Agent $agent Module.
	 */
	public function __construct( Agent $agent ) {
		$this->agent = $agent;
		$this->log   = new CallLog( $agent );
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		// The old page slug has no menu entry, so WordPress refuses it while
		// building the menu, before admin_init: as "not found" from
		// WordPress 7.2, and as "access denied" before that.
		add_action( 'wp_admin_page_not_found', array( $this, 'redirect_legacy_page' ), 1 );
		add_action( 'admin_page_access_denied', array( $this, 'redirect_legacy_page' ), 1 );

		// The vendor knows the address of the site, and not the folder WordPress is in.
		add_action( 'template_redirect', array( $this, 'redirect_legacy_page' ), 1 );

		// A vendor can print the page anywhere, so the forms post to admin-post.php.
		add_action( 'admin_post_' . $this->post_action(), array( $this, 'handle_post' ) );
		add_action( 'admin_post_nopriv_' . $this->post_action(), array( $this, 'handle_post' ) );
	}

	/**
	 * The `action` field of the agent forms.
	 *
	 * @return string
	 */
	private function post_action(): string {
		return 'trustedlogin_agent_' . $this->agent->ns();
	}

	/**
	 * Slug of the Grant Support Access page.
	 *
	 * @return string
	 */
	public function page_slug(): string {
		$ns = $this->agent->ns();

		/** This filter is documented in src/Admin.php */
		return (string) apply_filters( 'trustedlogin/' . $ns . '/admin/menu/menu_slug', 'grant-' . $ns . '-access' );
	}

	/**
	 * Whether the SDK adds the page to the admin menu.
	 *
	 * @return bool
	 */
	private function has_menu(): bool {
		$config = $this->agent->config();

		return $config->get_setting( 'menu' ) && false !== $config->get_setting( 'menu/slug', null );
	}

	/**
	 * URL of the Grant Support Access page. When the vendor prints it on a page
	 * of its own: the page where access was last given, or the Dashboard.
	 *
	 * @param array $args Query args to add.
	 *
	 * @return string
	 */
	public function page_url( array $args = array() ): string {
		if ( ! $this->has_menu() ) {
			return add_query_arg( $args, (string) get_option( $this->agent->storage()->option( 'agent_page' ), admin_url() ) );
		}

		$parent = $this->agent->config()->get_setting( 'menu/slug', null );
		$base   = ( is_string( $parent ) && '.php' === substr( $parent, -4 ) ) ? $parent : 'admin.php';

		return add_query_arg( array_merge( array( 'page' => $this->page_slug() ), $args ), admin_url( $base ) );
	}

	/**
	 * The page this request was sent from, without what would repeat an action
	 * or open a request link again.
	 *
	 * @return string Empty when it is not known.
	 */
	private function previous_page(): string {
		$page = (string) wp_get_referer();

		return '' === $page ? '' : remove_query_arg( array_merge( CallLog::QUERY_ARGS, array( 'tl_req', 'tl_sig', Endpoint::REVOKE_SUPPORT_QUERY_PARAM, '_wpnonce' ) ), $page );
	}

	/**
	 * Remembers the page access is given on, for links to it, when only the
	 * vendor knows its address.
	 *
	 * @return void
	 */
	public function remember_page(): void {
		$page = $this->previous_page();
		$page = '' === $page ? '' : (string) \WP_Http::make_absolute_url( $page, admin_url() );

		// Not the popup on the login page.
		if ( ! $this->has_menu() && 0 === strpos( $page, admin_url() ) ) {
			update_option( $this->agent->storage()->option( 'agent_page' ), $page, false );
		}
	}

	/**
	 * Redirects to the page with the form that was posted, and ends the request.
	 *
	 * @param array $args Query args to add.
	 *
	 * @return void
	 */
	private function go_back( array $args = array() ): void {
		$page = $this->previous_page();

		wp_safe_redirect( '' === $page ? $this->page_url( $args ) : add_query_arg( $args, $page ) );
		exit;
	}

	/**
	 * Sends the old agent screen address, and that of a request link on the
	 * front end, to the Grant Support Access page with its query arguments.
	 *
	 * @return void
	 */
	public function redirect_legacy_page(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Redirect only; nothing is changed.
		if ( ! isset( $_GET['page'] ) || self::LEGACY_PAGE_PREFIX . $this->agent->ns() !== sanitize_text_field( wp_unslash( $_GET['page'] ) ) ) {
			return;
		}

		$args = array();
		foreach ( array( 'tl_req', 'tl_sig' ) as $key ) {
			if ( isset( $_GET[ $key ] ) ) {
				$args[ $key ] = sanitize_text_field( wp_unslash( $_GET[ $key ] ) );
			}
		}
		// phpcs:enable

		wp_safe_redirect( $this->page_url( $args ) );
		exit;
	}

	/**
	 * Whether the current user may see agent access on the page.
	 *
	 * @return bool
	 */
	public function can_view(): bool {
		return $this->agent->current_user_can_stop();
	}

	/**
	 * Capability for the menu entry when the user cannot create users.
	 *
	 * @return string
	 */
	public function view_capability(): string {
		return current_user_can( $this->agent->grant_capability() ) ? $this->agent->grant_capability() : 'manage_options';
	}

	/**
	 * Loads operations and runs maintenance. Tables are created at the first
	 * grant, not here; existing tables are migrated by the maintenance.
	 *
	 * @return void
	 */
	public function prepare(): void {
		if ( $this->prepared ) {
			return;
		}
		$this->prepared = true;

		if ( ! $this->can_view() ) {
			return;
		}

		$this->agent->registry()->load();
		$this->agent->cron();
	}

	/**
	 * Notice key for the current user.
	 *
	 * @return string
	 */
	private function notice_key(): string {
		return 'tl_agent_notice_' . md5( $this->agent->ns() . '|' . get_current_user_id() );
	}

	/**
	 * Stores a notice for the next page view.
	 *
	 * @param string $type success or error.
	 * @param string $text Text.
	 *
	 * @return void
	 */
	public function flash( string $type, string $text ): void {
		set_transient(
			$this->notice_key(),
			array(
				'type' => $type,
				'text' => $text,
			),
			120
		);
	}

	/**
	 * Handles the agent forms of the page.
	 *
	 * @return void
	 */
	public function handle_post(): void {
		if ( ! $this->agent->is_owner() ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			wp_safe_redirect( wp_login_url( $this->previous_page() ) );
			exit;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonces are checked per action below.
		$action   = isset( $_POST['tl_agent_action'] ) ? sanitize_key( wp_unslash( $_POST['tl_agent_action'] ) ) : '';
		$grant_id = isset( $_POST['grant_id'] ) ? sanitize_key( wp_unslash( $_POST['grant_id'] ) ) : '';
		// phpcs:enable

		$this->prepare();

		check_admin_referer( $this->post_action() . '_' . $action . '_' . $grant_id );

		if ( 'grant' === $action ) {
			$this->handle_grant();
			return;
		}

		$grants  = $this->agent->grants();
		$user_id = get_current_user_id();
		$done    = false;

		switch ( $action ) {
			case 'pause':
				$done = $this->agent->current_user_can_stop() && $grants->pause( $grant_id, 'customer', '', array(), '', $user_id );
				break;
			case 'end':
				$done = $this->agent->current_user_can_stop() && $grants->end( $grant_id, Agent::end_reason_of( $user_id ), '', array(), '', $user_id );
				break;
			case 'end_all':
				$done = $this->agent->current_user_can_stop() && $grants->end_all( Agent::end_reason_of( $user_id ), $user_id );
				break;
			case 'resume':
				$done = current_user_can( $this->agent->grant_capability() ) && $grants->resume( $grant_id, $user_id );
				break;
		}

		if ( $done ) {
			$this->flash( 'success', 'end_all' === $action ? __( 'Agent access ended.', 'trustedlogin' ) : __( 'Done.', 'trustedlogin' ) );
		} else {
			$this->flash( 'error', __( 'That change could not be made. The grant may have changed in the meantime.', 'trustedlogin' ) );
		}

		$this->go_back();
	}

	/**
	 * Handles the Grant button of the request panel.
	 *
	 * @return void
	 */
	private function handle_grant(): void {
		if ( ! current_user_can( $this->agent->grant_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to grant agent access.', 'trustedlogin' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Checked above.
		$req        = isset( $_POST['tl_req'] ) ? sanitize_text_field( wp_unslash( $_POST['tl_req'] ) ) : '';
		$sig        = isset( $_POST['tl_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['tl_sig'] ) ) : '';
		$ops        = isset( $_POST['operations'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['operations'] ) ) : array();
		$inactivity = isset( $_POST['inactivity'] ) ? absint( $_POST['inactivity'] ) : Grants::DEFAULT_INACTIVITY;
		// phpcs:enable

		if ( ! in_array( $inactivity, self::INACTIVITY, true ) ) {
			$inactivity = Grants::DEFAULT_INACTIVITY;
		}

		$link = $this->verify_link( $req, $sig );
		$row  = is_wp_error( $link ) ? $link : $this->agent->grant( $link, $ops, $inactivity );

		if ( is_wp_error( $row ) ) {
			$this->flash( 'error', $row->get_error_message() );
			$this->go_back(
				array(
					'tl_req' => $req,
					'tl_sig' => $sig,
				)
			);
		}

		$this->flash( 'success', __( 'Agent access granted.', 'trustedlogin' ) );
		$this->go_back();
	}

	/**
	 * Fetches the key list and verifies a link, when this site can use one.
	 *
	 * @param string $req Payload.
	 * @param string $sig Signature.
	 *
	 * @return array|WP_Error
	 */
	private function verify_link( string $req, string $sig ) {
		$problem = $this->agent->link_problem();

		if ( '' !== $problem ) {
			return new WP_Error( 'delivery_unavailable', $problem );
		}

		$key_list = $this->agent->keys()->fetch();

		if ( is_wp_error( $key_list ) ) {
			return new WP_Error( 'keys_unavailable', __( 'This site could not check the request with the support team\'s server. Try again in a few minutes.', 'trustedlogin' ) );
		}

		return Link::verify( $this->agent, $req, $sig, $key_list, time() );
	}

	/**
	 * Whether this site reaches its own agent address, and whether the vendor
	 * publishes a key that an agent grant can use. Remembered for ten minutes,
	 * or two when something failed, because each test can wait for a timeout.
	 *
	 * @return array{loopback: bool, key: bool}
	 */
	private function checks(): array {
		$name   = 'tl_agent_checks_' . md5( $this->agent->ns() . '|' . Codec::site_audience() );
		$checks = get_transient( $name );

		if ( ! is_array( $checks ) || ! isset( $checks['loopback'], $checks['key'] ) ) {
			$checks = array(
				'loopback' => $this->loopback_ok(),
				'key'      => $this->agent->has_active_key(),
			);
			set_transient( $name, $checks, in_array( false, $checks, true ) ? 2 * MINUTE_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		}

		return $checks;
	}

	/**
	 * Sends an unsigned request to the agent route on this site. The route
	 * refuses it as `bad_request` before reading any grant, or as
	 * `not_configured` before the first agent grant creates the tables.
	 * Either refusal shows the route is reachable.
	 *
	 * @return bool Whether the route answered.
	 */
	public function loopback_ok(): bool {
		// The address the vendor's Connector calls.
		$url = Codec::site_audience() . '/?rest_route=' . $this->agent->route()->route();

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => '{}',
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$status   = (int) wp_remote_retrieve_response_code( $response );
		$data     = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$code     = is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ? $data['code'] : '';
		$expected = array(
			'bad_request'    => 400,
			'not_configured' => 503,
		);

		return isset( $expected[ $code ] ) && $expected[ $code ] === $status && false === ( $data['ok'] ?? null );
	}

	/**
	 * Whether a form shows the agent parts of this page. The first form of the
	 * namespace that asks does.
	 *
	 * @param object $form Form, which can be of another copy of the SDK.
	 *
	 * @return bool
	 */
	public function is_for_form( $form ): bool {
		$this->form = $this->form ?? $form;

		return $this->form === $form;
	}

	/**
	 * Everything the agent module adds above the support access screen:
	 * notices, the request panel and the shared access list.
	 *
	 * @param array  $human_rows     Support login rows: title, meta, expires, actions (HTML).
	 * @param string $revoke_all_url Revoke-all URL for support logins, or empty.
	 *
	 * @return string
	 */
	public function top_html( array $human_rows, string $revoke_all_url ): string {
		$this->prepare();
		$this->enqueue_style();

		return '<div class="tl-agent tl-agent-' . esc_attr( $this->agent->ns() ) . '">'
			. $this->notices_html()
			. $this->request_panel_html()
			. $this->access_list_html( $human_rows, $revoke_all_url )
			. '</div>';
	}

	/**
	 * What the agent module adds above the form in the popup on the login page,
	 * which a vendor can open from its own site.
	 *
	 * @return string
	 */
	public function popup_top_html(): string {
		$this->prepare();
		$this->enqueue_style();

		return '<div class="tl-agent tl-agent-' . esc_attr( $this->agent->ns() ) . '">' . $this->notices_html() . '</div>';
	}

	/**
	 * Page body for a user who can see agent access but cannot create users.
	 *
	 * @return string
	 */
	public function standalone_html(): string {
		return '<div class="wrap"><h1>' . esc_html__( 'Support access', 'trustedlogin' ) . '</h1>' . $this->top_html( array(), '' ) . '</div>';
	}

	/**
	 * Stored notice, shown once.
	 *
	 * @return string
	 */
	private function notices_html(): string {
		$out    = '';
		$notice = get_transient( $this->notice_key() );

		if ( is_array( $notice ) ) {
			delete_transient( $this->notice_key() );
			$out .= sprintf( '<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr( $notice['type'] ), esc_html( $notice['text'] ) );
		}

		$storage = $this->agent->storage();

		// Before the first grant there are no tables, and nothing is wrong.
		if ( $this->can_view() && ( $storage->installed() || ! $storage->names_fit() ) ) {
			$reason = $storage->unavailable_reason();
			if ( '' !== $reason ) {
				$out .= self::unavailable_html( $reason );
			}
		}

		return $out;
	}

	/**
	 * Says that agent access is not available, and why.
	 *
	 * @param string $reason Reason.
	 *
	 * @return string
	 */
	private static function unavailable_html( string $reason ): string {
		return '<div class="notice notice-warning inline"><p>' . esc_html__( 'Agent access is not available on this site.', 'trustedlogin' ) . ' ' . esc_html( $reason ) . '</p></div>';
	}

	/**
	 * The request panel for a signed link in the URL.
	 *
	 * @return string
	 */
	public function request_panel_html(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Display of a signed link; the signature is checked.
		$req = isset( $_GET['tl_req'] ) ? sanitize_text_field( wp_unslash( $_GET['tl_req'] ) ) : '';
		$sig = isset( $_GET['tl_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['tl_sig'] ) ) : '';
		// phpcs:enable

		if ( '' === $req ) {
			return '';
		}

		if ( ! current_user_can( $this->agent->grant_capability() ) ) {
			return '<div class="notice notice-error inline"><p>' . esc_html__( 'You do not have permission to grant agent access.', 'trustedlogin' ) . '</p></div>';
		}

		if ( ! $this->agent->storage()->available() ) {
			return '';
		}

		$problem = $this->agent->offer_error();

		if ( $problem ) {
			return self::unavailable_html( $problem->get_error_message() );
		}

		$link = $this->verify_link( $req, $sig );

		if ( is_wp_error( $link ) ) {
			return '<div class="notice notice-error inline tl-agent-link-error"><p>' . esc_html( $link->get_error_message() ) . '</p></div>';
		}

		$vendor = (string) $this->agent->config()->get_setting( 'vendor/title', '' );
		$actor  = self::actor_text();

		$html = '<div class="tl-agent-panel" id="tl-agent-request">';
		/* translators: %s: vendor name. */
		$html .= '<h2>' . esc_html( sprintf( __( '%s is asking for AI agent access', 'trustedlogin' ), $vendor ) ) . '</h2>';

		if ( ! $this->checks()['loopback'] ) {
			$html .= '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site could not reach its own agent address. A security plugin or a host rule may block agent requests. You can still grant access; requests from outside may work.', 'trustedlogin' ) . '</p></div>';
		}

		/* translators: 1: who will use the access, 2: vendor name. */
		$html .= '<p>' . esc_html( sprintf( __( 'Who will use it: %1$s, on behalf of %2$s.', 'trustedlogin' ), $actor[ $link['actor_type'] ], $vendor ) ) . '</p>';
		$html .= '<p><strong>' . esc_html__( 'Reason:', 'trustedlogin' ) . '</strong> ' . esc_html( $link['reason'] ) . '<br />';
		$html .= '<strong>' . esc_html__( 'Support reference:', 'trustedlogin' ) . '</strong> ' . esc_html( $link['reference'] );
		if ( isset( $link['vendor_website'] ) && is_string( $link['vendor_website'] ) ) {
			$html .= '<br /><strong>' . esc_html__( 'Requested from:', 'trustedlogin' ) . '</strong> ' . esc_html( $link['vendor_website'] );
		}
		$html .= '</p>';

		$html .= $this->form_start( 'grant', '' );
		$html .= '<input type="hidden" name="tl_req" value="' . esc_attr( $req ) . '" />';
		$html .= '<input type="hidden" name="tl_sig" value="' . esc_attr( $sig ) . '" />';

		$html .= $this->operations_list( (array) $link['operations'], 'operations[]' );

		$support = $this->agent->active_support();
		$format  = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$until   = $support
			/* translators: %s: date and time. */
			? __( 'Access lasts until %s, and ends sooner if support access ends.', 'trustedlogin' )
			/* translators: %s: date and time. */
			: __( 'Access lasts until %s.', 'trustedlogin' );
		$html .= '<p>' . esc_html( sprintf( $until, wp_date( $format, Agent::link_expiry( $link, $support ) ) ) ) . '</p>';
		$html .= $this->inactivity_select( 'inactivity' );

		/* translators: %s: vendor name. */
		$html .= '<p class="description">' . $this->disclosure_html( (string) $link['actor_type'] ) . ' ' . esc_html( sprintf( __( 'Every request is recorded in the access list below, and %s keeps its own record. You can pause or end access there at any time.', 'trustedlogin' ), $vendor ) ) . '</p>';
		$html .= '<p><button type="submit" class="button button-primary" name="tl_agent_grant">' . esc_html__( 'Grant AI agent access', 'trustedlogin' ) . '</button></p>';
		$html .= '</form></div>';

		return $html;
	}

	/**
	 * Says who reads what the agent gets from this site.
	 *
	 * @param string $actors Who may use the access: `staff`, `bot` or `any`.
	 *
	 * @return string
	 */
	private function disclosure_html( string $actors ): string {
		$vendor   = (string) $this->agent->config()->get_setting( 'vendor/title', '' );
		$provider = $this->agent->ai_provider();

		/* translators: 1: vendor name, 2: name of an AI service. */
		$html = esc_html( sprintf( __( 'What it finds goes to %1$s and its AI service, %2$s.', 'trustedlogin' ), $vendor, $provider['name'] ) );

		if ( 'bot' !== $actors ) {
			$html .= ' ' . esc_html__( 'Its support staff may use other AI tools too.', 'trustedlogin' );
		}

		if ( '' !== $provider['privacy_url'] ) {
			/* translators: %s: name of an AI service. */
			$html .= ' <a href="' . esc_url( $provider['privacy_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( sprintf( __( 'Privacy policy of %s', 'trustedlogin' ), $provider['name'] ) ) . '</a>';
		}

		return $html;
	}

	/**
	 * The inactivity chooser.
	 *
	 * @param string $name Field name.
	 *
	 * @return string
	 */
	private function inactivity_select( string $name ): string {
		$html = '<select name="' . esc_attr( $name ) . '">';
		foreach ( self::INACTIVITY as $seconds ) {
			$html .= '<option value="' . esc_attr( (string) $seconds ) . '"' . selected( $seconds, Grants::DEFAULT_INACTIVITY, false ) . '>' . esc_html( human_time_diff( 0, $seconds ) ) . '</option>';
		}

		/* translators: %s: a menu with times, such as 1 day. */
		return '<details class="tl-agent-choosers"><summary>' . esc_html__( 'More options', 'trustedlogin' ) . '</summary><label>' . sprintf( esc_html__( 'Pause after %s without use', 'trustedlogin' ), $html . '</select>' ) . '</label></details>';
	}

	/**
	 * Operation checkboxes: first those that start ticked, then those that can
	 * return personal data, then those that the vendor wrote. The SDK decides
	 * where one goes, never the vendor.
	 *
	 * @param string[] $names      Operation names.
	 * @param string   $field_name Field name for the checkboxes.
	 *
	 * @return string
	 */
	private function operations_list( array $names, string $field_name ): string {
		$vendor = (string) $this->agent->config()->get_setting( 'vendor/title', '' );
		$boxes  = array_fill_keys( array( 'plain', 'personal', 'vendor' ), '' );

		foreach ( array_intersect( $names, $this->agent->offered_operations() ) as $name ) {
			$op    = $this->agent->registry()->get( $name );
			$group = $op['sensitive'] ? 'personal' : 'plain';
			$group = Registry::OF_VENDOR === $op['origin'] ? 'vendor' : $group;

			$boxes[ $group ] .= $this->operation_box( $name, $op, $field_name );
		}

		/* translators: %s: vendor name. */
		$only_if = sprintf( __( 'Tick these only if %s asks.', 'trustedlogin' ), $vendor );
		$groups  = array(
			'personal' => array( __( 'Can include personal data', 'trustedlogin' ), $only_if . ' ' . Description::about_cleaning() ),
			/* translators: %s: vendor name. */
			'vendor'   => array( sprintf( __( 'Written by %s', 'trustedlogin' ), $vendor ), __( 'TrustedLogin cannot check what these read.', 'trustedlogin' ) . ' ' . $only_if ),
		);

		$html = '<fieldset class="tl-agent-ops"><legend>' . esc_html__( 'The agent can only do what you tick here', 'trustedlogin' ) . '</legend>' . ( '' === $boxes['plain'] ? '' : '<ul>' . $boxes['plain'] . '</ul>' );

		foreach ( $groups as $group => $texts ) {
			if ( '' === $boxes[ $group ] ) {
				continue;
			}

			// The box and the request panel can both have it.
			$id = 'tl-agent-' . $this->agent->ns() . '-' . sanitize_key( $field_name ) . '--' . $group;

			$html .= '<fieldset class="tl-agent-ops__group" aria-describedby="' . esc_attr( $id ) . '"><legend>' . esc_html( $texts[0] ) . '</legend>';
			$html .= '<p id="' . esc_attr( $id ) . '" class="description">' . esc_html( $texts[1] ) . '</p>';
			$html .= '<ul>' . $boxes[ $group ] . '</ul></fieldset>';
		}

		return $html . '</fieldset>';
	}

	/**
	 * One operation: a tick box with its label, and the rest to open.
	 *
	 * @param string $name       Name.
	 * @param array  $op         Operation.
	 * @param string $field_name Field name for the checkbox.
	 *
	 * @return string
	 */
	private function operation_box( string $name, array $op, string $field_name ): string {
		$warning = $op['sensitive'] ? (string) $op['warning'] : '';
		$texts   = array( (string) $op['description'] );
		$note    = '';
		$about   = '';
		$short   = self::reads_short( $op['reads'] );
		$finds   = is_callable( $op['finds'] ) ? (string) call_user_func( $op['finds'] ) : '';

		if ( '' !== $short ) {
			$note .= '<p class="description tl-agent-ops__note"><code>' . esc_html( $short ) . '</code></p>';
		}

		if ( '' !== $finds ) {
			$note .= '<p class="description tl-agent-ops__note">' . esc_html( $finds ) . '</p>';
		}

		if ( '' !== $warning && $op['has_own_warning'] ) {
			// What the vendor wrote for this one is not hidden.
			$id    = 'tl-agent-' . $this->agent->ns() . '-' . sanitize_key( $field_name ) . '-' . $name . '-warning';
			$note .= '<p id="' . esc_attr( $id ) . '" class="description tl-agent-ops__note">' . esc_html( $warning ) . '</p>';
			$about = ' aria-describedby="' . esc_attr( $id ) . '"';
		} elseif ( Description::warning() !== $warning ) {
			$texts[] = $warning;
		}

		if ( Registry::DESCRIBED === $op['origin'] && $op['has_vendor_code'] ) {
			/* translators: %s: vendor name. */
			$texts[] = sprintf( __( 'A function written by %s gives the values. TrustedLogin cannot check where it takes them from.', 'trustedlogin' ), (string) $this->agent->config()->get_setting( 'vendor/title', '' ) );
		}

		foreach ( self::not_secret_reasons( $op['output_schema'] ) as $field => $why ) {
			/* translators: 1: field name, 2: reason the vendor gives. */
			$texts[] = sprintf( __( 'Returns %1$s: %2$s', 'trustedlogin' ), $field, $why );
		}

		$html = '<li><label><input type="checkbox" name="' . esc_attr( $field_name ) . '" value="' . esc_attr( $name ) . '"' . ( $op['sensitive'] ? '' : ' checked="checked"' ) . $about . ' /> <span>' . esc_html( $op['label'] ) . '</span></label>';
		/* translators: %s: name of an action of the agent, such as "List plugins and themes". */
		$html .= $note . '<details><summary aria-label="' . esc_attr( sprintf( __( 'Details: %s', 'trustedlogin' ), $op['label'] ) ) . '">' . esc_html__( 'Details', 'trustedlogin' ) . '</summary>';

		foreach ( array_diff( $texts, array( '' ) ) as $text ) {
			$html .= '<p class="description">' . esc_html( $text ) . '</p>';
		}

		return $html . self::reads_html( $op['reads'] ) . '</details></li>';
	}

	/**
	 * The names in the database that an operation reads, with the vendor's
	 * text for each. The vendor chose those texts, so the names stand beside them.
	 *
	 * @param array $reads `of` and `fields`, or empty.
	 *
	 * @return string
	 */
	private static function reads_html( array $reads ): string {
		$names = array();

		foreach ( $reads['fields'] ?? array() as $name => $text ) {
			$names[] = '<code>' . esc_html( (string) $name ) . '</code>' . ( '' === $text ? '' : ' (' . esc_html( $text ) . ')' );
		}

		return $names ? '<p class="description">' . esc_html__( 'The names in the database of everything it reads:', 'trustedlogin' ) . ' ' . implode( ', ', $names ) . '</p>' : '';
	}

	/**
	 * What an operation reads, in the names of the database: the type of the
	 * objects, or the first options.
	 *
	 * @param array $reads `of` and `fields`, or empty.
	 *
	 * @return string
	 */
	public static function reads_short( array $reads ): string {
		if ( isset( $reads['of'] ) ) {
			return (string) $reads['of'];
		}

		$names = array();

		foreach ( array_keys( (array) ( $reads['fields'] ?? array() ) ) as $name ) {
			$names[] = strtok( (string) $name, '.' );
		}

		$names = array_unique( $names );
		$shown = implode( ', ', array_slice( $names, 0, self::NAMES_SHOWN ) );
		$more  = count( $names ) - self::NAMES_SHOWN;

		/* translators: 1: names of settings. 2: how many more there are. */
		return $more > 0 ? sprintf( __( '%1$s and %2$d more', 'trustedlogin' ), $shown, $more ) : $shown;
	}

	/**
	 * The tick box for agent access on the Grant form, and what it opens. Empty for a
	 * user without the grant capability. While support access is active it has
	 * a button of its own, and is empty when agent access is open.
	 *
	 * @param bool $has_support Whether support access is active.
	 *
	 * @return string
	 */
	public function grant_option_html( bool $has_support = false ): string {
		$this->prepare();

		if ( ! current_user_can( $this->agent->grant_capability() ) || ! $this->agent->storage()->available() ) {
			return '';
		}

		$names = $this->agent->offered_operations();

		if ( ! $names ) {
			return '';
		}

		if ( $has_support && $this->agent->storage()->ready() && $this->agent->grants()->count_open() ) {
			return '';
		}

		$problem = $this->agent->offer_error();

		if ( $problem ) {
			// The customer can do nothing about a missing setting.
			return 'no_ai_provider' === $problem->get_error_code() ? '' : self::unavailable_html( $problem->get_error_message() );
		}

		$vendor  = (string) $this->agent->config()->get_setting( 'vendor/title', '' );
		$ns      = $this->agent->ns();
		$details = 'tl-agent-' . $ns . '-details';
		$labels  = array(
			/* translators: %s: vendor name. */
			'staff' => __( 'Let %s\'s support team use an AI agent on this site', 'trustedlogin' ),
			/* translators: %s: vendor name. */
			'bot'   => __( 'Let %s\'s automated support agent (AI) work on this site', 'trustedlogin' ),
			/* translators: %s: vendor name. */
			'any'   => __( 'Let %s\'s support team or automated agent use AI on this site', 'trustedlogin' ),
		);

		$checks = $this->checks();

		if ( ! $checks['key'] ) {
			return '';
		}

		$this->enqueue_script();

		$room       = $this->agent->handle_room( $names );
		$data       = array(
			'tl-namespace' => $ns,
			'ajaxurl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( 'tl_nonce-' . get_current_user_id() ),
			'page'         => esc_url_raw( remove_query_arg( array( Endpoint::REVOKE_SUPPORT_QUERY_PARAM, '_wpnonce' ) ) ),
			'choose'       => __( 'Choose at least one action the agent can run, or untick the AI agent box.', 'trustedlogin' ),
			'sizes'        => wp_json_encode( $room['sizes'] ),
			'room'         => (string) $room['room'],
			'too-large'    => Agent::too_large_text(),
			'busy'         => __( 'Allowing AI agent access...', 'trustedlogin' ),
			'failed'       => __( 'AI agent access was not added. Try again in a few minutes.', 'trustedlogin' ),
		);
		$attributes = '';
		foreach ( $data as $key => $value ) {
			$attributes .= ' data-' . $key . '="' . esc_attr( $value ) . '"';
		}

		// The customer ticks the box; it never starts ticked.
		$html  = '<div class="tl-agent tl-agent-' . esc_attr( $ns ) . ' tl-agent-option"' . $attributes . '>';
		$html .= '<label class="tl-agent-option__toggle"><input type="checkbox" name="tl_agent[enabled]" value="1" aria-controls="' . esc_attr( $details ) . '" /> <strong>' . esc_html( sprintf( $labels[ $this->agent->actor_policy() ], $vendor ) ) . '</strong></label>';
		$html .= '<div class="tl-agent-option__details" hidden id="' . esc_attr( $details ) . '">';
		/* translators: %d: number of hours. */
		$html .= '<p class="description">' . esc_html( sprintf( __( 'It stops when support access ends, after %d hours at most. This page shows every request, and you can stop it here at any time.', 'trustedlogin' ), (int) ( Grants::MAX_SECONDS / HOUR_IN_SECONDS ) ) ) . '</p>';
		$html .= '<p class="description">' . $this->disclosure_html( $this->agent->actor_policy() ) . '</p>';

		if ( ! $checks['loopback'] ) {
			$html .= '<p class="tl-agent-warning">' . esc_html__( 'This site could not reach its own agent address. A security plugin or a host rule may block agent requests. You can still allow it; requests from outside may work.', 'trustedlogin' ) . '</p>';
		}

		$html .= $this->operations_list( $names, 'tl_agent[operations][]' );
		$html .= $this->inactivity_select( 'tl_agent[inactivity]' );
		if ( $has_support ) {
			$html .= '<p><button type="button" class="button button-primary tl-agent-allow">' . esc_html__( 'Allow AI agent access', 'trustedlogin' ) . '</button></p>';
		}
		$html .= '<p class="tl-agent-option__status" role="alert"></p>';
		$html .= '</div></div>';

		return $html;
	}

	/**
	 * The code that a bot needs to start, for the customer to send to support
	 * with the access key. The access key alone can be worked out from the
	 * address of the site, and customers post it in public.
	 *
	 * @return string Empty when no bot may use this site, and for a support login.
	 */
	public function agent_code_html(): string {
		$support = current_user_can( $this->agent->grant_capability() ) && $this->agent->storage()->ready() ? $this->agent->active_support() : null;
		$row     = $support ? $this->agent->grants()->open_for_support( $support['id'] ) : null;

		if ( ! $row || 'staff' === $row['actor_policy'] || '' === $row['agent_code'] ) {
			return '';
		}

		$this->enqueue_script();

		$ns     = $this->agent->ns();
		$id     = 'tl-agent-' . $ns . '-code';
		$vendor = (string) $this->agent->config()->get_setting( 'vendor/title', '' );

		return '<div class="tl-agent tl-agent-' . esc_attr( $ns ) . ' tl-agent-code">'
			. '<h3><label for="' . esc_attr( $id ) . '">' . esc_html__( 'Agent code:', 'trustedlogin' ) . '</label></h3>'
			/* translators: %s: vendor name. */
			. '<p id="' . esc_attr( $id ) . '-about">' . esc_html( sprintf( __( 'Send it to support with your access key. The automated support agent needs it to start. Only send it to %s, and never post it in public.', 'trustedlogin' ), $vendor ) ) . '</p>'
			. '<p><input type="text" readonly size="12" id="' . esc_attr( $id ) . '" class="tl-agent-code__field code" value="' . esc_attr( implode( '-', str_split( $row['agent_code'], 5 ) ) ) . '" aria-describedby="' . esc_attr( $id ) . '-about" /> '
			. '<button type="button" class="button tl-agent-code__copy" data-copied="' . esc_attr__( 'Copied', 'trustedlogin' ) . '">' . esc_html__( 'Copy the agent code', 'trustedlogin' ) . '</button> <span role="status"></span></p></div>';
	}

	/**
	 * Adds this copy's stylesheet when another plugin of the vendor registered
	 * its own first. An older copy has no styles for agent access.
	 *
	 * @return void
	 */
	private function enqueue_style(): void {
		$ns         = $this->agent->ns();
		$registered = wp_styles()->query( 'trustedlogin-' . $ns, 'registered' );
		$own        = (string) $this->agent->config()->get_setting( 'paths/css' );

		if ( $registered && $own !== $registered->src && $this->agent->config()->get_setting( 'register_assets', true ) ) {
			wp_enqueue_style( 'trustedlogin-agent-' . $ns, $own, array(), Client::VERSION );
		}
	}

	/**
	 * Adds the script of the agent box to the page. It is not part of
	 * trustedlogin.js, because the page can load that file from an older copy
	 * of the SDK in another plugin of the vendor.
	 *
	 * @return void
	 */
	private function enqueue_script(): void {
		$handle = 'trustedlogin-agent-' . $this->agent->ns();

		if ( ! wp_script_is( $handle, 'registered' ) ) {
			wp_register_script( $handle, false, array( 'jquery' ), Client::VERSION, true );
			wp_add_inline_script( $handle, sprintf( '( %s )( jQuery, %s );', self::SCRIPT, wp_json_encode( $this->agent->ns() ) ) );
		}

		wp_enqueue_script( $handle );
	}

	/**
	 * Fields marked as not secret, with the vendor's reason.
	 *
	 * @param array  $schema Output schema.
	 * @param string $path   Path.
	 *
	 * @return array
	 */
	private static function not_secret_reasons( array $schema, string $path = '' ): array {
		$out = array();
		foreach ( (array) ( $schema['properties'] ?? array() ) as $prop => $prop_schema ) {
			$name = '' === $path ? (string) $prop : $path . '.' . $prop;
			if ( ! empty( $prop_schema['x-tl-not-secret'] ) && isset( $prop_schema['x-tl-not-secret-reason'] ) ) {
				$out[ $name ] = (string) $prop_schema['x-tl-not-secret-reason'];
			}
			$out = array_merge( $out, self::not_secret_reasons( (array) $prop_schema, $name ) );
		}
		if ( isset( $schema['items'] ) && is_array( $schema['items'] ) ) {
			$out = array_merge( $out, self::not_secret_reasons( $schema['items'], $path . '[]' ) );
		}
		return $out;
	}

	/**
	 * One list of every access to the site: support logins and agent grants.
	 *
	 * @param array  $human_rows     Support login rows.
	 * @param string $revoke_all_url Revoke-all URL for support logins, or empty.
	 *
	 * @return string
	 */
	public function access_list_html( array $human_rows, string $revoke_all_url ): string {
		$has_storage = $this->can_view() && $this->agent->storage()->ready();
		$total       = $has_storage ? $this->agent->grants()->count_all() : 0;
		$page        = CallLog::page_number( CallLog::query_arg( 'tl_agent_list_page' ), $total, self::GRANTS_PER_PAGE );
		$grants      = $total ? $this->agent->grants()->all( self::GRANTS_PER_PAGE, ( $page - 1 ) * self::GRANTS_PER_PAGE ) : array();
		$format      = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		if ( ! $human_rows && ! $grants ) {
			return '';
		}

		$html = '<div class="tl-agent-list" id="tl-agent-access-list"><h2>' . esc_html__( 'Access to this site', 'trustedlogin' ) . '</h2>';

		foreach ( $human_rows as $row ) {
			$html .= '<div class="tl-agent-item" data-access="support-login"><div class="tl-agent-main">';
			$html .= '<span class="tl-agent-badge">' . esc_html__( 'Support login', 'trustedlogin' ) . '</span><strong>' . esc_html( $row['title'] ) . '</strong>';
			$html .= '<div class="tl-agent-meta">' . esc_html( $row['meta'] );
			if ( ! empty( $row['expires'] ) ) {
				/* translators: %s: date and time. */
				$html .= ' &middot; ' . esc_html( sprintf( __( 'Expires %s', 'trustedlogin' ), wp_date( $format, (int) $row['expires'] ) ) );
			}
			$html .= '</div></div><div class="tl-agent-actions">' . $row['actions'] . '</div></div>';
		}

		$can_grant = current_user_can( $this->agent->grant_capability() );
		$can_stop  = $this->agent->current_user_can_stop();

		foreach ( $grants as $row ) {
			$status = (string) $row['status'];
			$label  = array(
				'active' => __( 'Active', 'trustedlogin' ),
				'paused' => __( 'Paused', 'trustedlogin' ),
				'ended'  => __( 'Ended', 'trustedlogin' ),
			);
			$state  = $label[ $status ] ?? $status;
			$why    = 'ended' === $status ? Agent::end_reason_text( (string) $row['end_reason'] ) : '';
			$why    = 'paused' === $status ? CallLog::pause_reason_text( $this->agent->ledger()->pause_reason( (string) $row['id'] ) ) : $why;
			if ( '' !== $why ) {
				/* translators: 1: Paused or Ended, 2: why. */
				$state = sprintf( __( '%1$s: %2$s', 'trustedlogin' ), $state, $why );
			}

			$ops = json_decode( (string) $row['operations'], true );

			$html .= '<div class="tl-agent-item" data-access="agent" data-grant="' . esc_attr( $row['id'] ) . '" data-status="' . esc_attr( $status ) . '"><div class="tl-agent-main">';
			$html .= '<span class="tl-agent-badge tl-agent-badge--agent">' . esc_html__( 'AI agent', 'trustedlogin' ) . '</span><strong>' . esc_html( '' !== $row['reference'] ? $row['reference'] : __( 'Agent access', 'trustedlogin' ) ) . '</strong> &middot; <span class="tl-agent-status">' . esc_html( $state ) . '</span>';
			$html .= '<div class="tl-agent-meta">';
			/* translators: %s: date and time. */
			$html .= esc_html( sprintf( 'ended' === $status ? __( 'Ran until %s', 'trustedlogin' ) : __( 'Expires %s', 'trustedlogin' ), wp_date( $format, 'ended' === $status && (int) $row['ended_at'] ? (int) $row['ended_at'] : (int) $row['expires_at'] ) ) );
			if ( 'ended' !== $status && '' !== (string) $row['support_id'] ) {
				$html .= ' &middot; ' . esc_html__( 'Ends with support access', 'trustedlogin' );
			}
			/* translators: 1: calls used, 2: call limit. */
			$html .= ' &middot; ' . esc_html( sprintf( __( '%1$d of %2$d calls', 'trustedlogin' ), (int) $row['call_count'], (int) $row['call_cap'] ) );
			$html .= '</div><div class="tl-agent-meta">' . esc_html( implode( ', ', array_map( array( $this->log, 'operation_label' ), array_map( 'strval', is_array( $ops ) ? array_keys( $ops ) : array() ) ) ) ) . '</div></div>';

			$actions = array();
			if ( 'active' === $status && $can_stop ) {
				$actions['pause'] = __( 'Pause', 'trustedlogin' );
			}
			if ( 'paused' === $status && $can_grant && (int) $row['expires_at'] > time() ) {
				$actions['resume'] = __( 'Resume', 'trustedlogin' );
			}
			if ( 'ended' !== $status && $can_stop ) {
				$actions['end'] = __( 'End', 'trustedlogin' );
			}

			$html .= '<div class="tl-agent-actions">';
			$name  = '' !== $row['reference']
				/* translators: %s: support reference. */
				? sprintf( __( 'AI agent access %s', 'trustedlogin' ), $row['reference'] )
				/* translators: %s: date and time. */
				: sprintf( __( 'AI agent access from %s', 'trustedlogin' ), wp_date( $format, (int) $row['created_at'] ) );
			foreach ( $actions as $action => $text ) {
				$html .= $this->action_form( $action, (string) $row['id'], $text, 'end' === $action ? 'button button-link-delete' : 'button', $name );
			}
			$html .= '</div>';

			$html .= $this->log->html( $row, $name ) . '</div>';
		}

		$html .= CallLog::pager( $page, $total, self::GRANTS_PER_PAGE, 'tl_agent_list_page', array(), 'tl-agent-access-list', __( 'AI agent access', 'trustedlogin' ) );
		$html .= $this->revoke_all_html( $revoke_all_url, (bool) $human_rows, $can_stop && $has_storage && $this->agent->grants()->count_open() > 0 );

		return $html . '</div>';
	}

	/**
	 * Who will use a grant, by actor policy.
	 *
	 * @return string[]
	 */
	public static function actor_text(): array {
		return array(
			'bot'   => __( 'an automated support agent (AI)', 'trustedlogin' ),
			'staff' => __( 'a support team member using an AI agent', 'trustedlogin' ),
			'any'   => __( 'a support team member or an automated support agent (AI)', 'trustedlogin' ),
		);
	}

	/**
	 * The Revoke all control. Revoking all support logins also ends every
	 * agent grant through {@see Agent::on_revoke()}; a user who cannot
	 * revoke support logins gets a control that ends agent access only.
	 *
	 * @param string $revoke_all_url Revoke-all URL for support logins, or empty.
	 * @param bool   $has_humans     Whether support logins exist.
	 * @param bool   $has_agents     Whether open agent grants exist that the user may end.
	 *
	 * @return string
	 */
	private function revoke_all_html( string $revoke_all_url, bool $has_humans, bool $has_agents ): string {
		if ( ! $has_humans && ! $has_agents ) {
			return '';
		}

		if ( '' !== $revoke_all_url ) {
			return '<div class="tl-agent-footer"><a class="button button-link-delete tl-agent-revoke-all" href="' . esc_url( $revoke_all_url ) . '">' . esc_html__( 'Revoke all access', 'trustedlogin' ) . '</a></div>';
		}

		if ( $has_agents ) {
			return '<div class="tl-agent-footer">' . $this->action_form( 'end_all', '', __( 'End all agent access', 'trustedlogin' ), 'button button-link-delete tl-agent-revoke-all' ) . '</div>';
		}

		return '';
	}

	/**
	 * The start of a form that {@see Screen::handle_post()} handles.
	 *
	 * @param string $action   Action.
	 * @param string $grant_id Grant id, or empty.
	 *
	 * @return string
	 */
	private function form_start( string $action, string $grant_id ): string {
		return '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. wp_nonce_field( $this->post_action() . '_' . $action . '_' . $grant_id, '_wpnonce', true, false )
			. '<input type="hidden" name="action" value="' . esc_attr( $this->post_action() ) . '" />'
			. '<input type="hidden" name="tl_agent_action" value="' . esc_attr( $action ) . '" />'
			. '<input type="hidden" name="grant_id" value="' . esc_attr( $grant_id ) . '" />';
	}

	/**
	 * A one-button form for a grant action.
	 *
	 * @param string $action   Action.
	 * @param string $grant_id Grant id, or empty.
	 * @param string $text     Button text.
	 * @param string $classes  Button classes.
	 * @param string $subject  What the button changes, for screen readers.
	 *
	 * @return string
	 */
	private function action_form( string $action, string $grant_id, string $text, string $classes, string $subject = '' ): string {
		return $this->form_start( $action, $grant_id )
			. '<button type="submit" class="' . esc_attr( $classes ) . '" name="tl_agent_' . esc_attr( $action ) . '">' . esc_html( $text ) . CallLog::hidden_text( $subject ) . '</button></form>';
	}
}
