<?php
/**
 * Customer screen for agent access.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `admin.php?page=trustedlogin-agent-{ns}`: the consent screen for a signed
 * request link, and the list of grants with their controls and event log.
 */
final class AdminPage {

	const LENGTHS = array( 3600, 14400, 28800, 86400, 259200, 604800 );

	const INACTIVITY = array( 900, 1800, 3600, 7200, 14400 );

	/**
	 * Module.
	 *
	 * @var Agent
	 */
	private $agent;

	/**
	 * Notice for this page view.
	 *
	 * @var array{type: string, text: string}|null
	 */
	private $notice = null;

	/**
	 * Constructor.
	 *
	 * @param Agent $agent Module.
	 */
	public function __construct( Agent $agent ) {
		$this->agent = $agent;
	}

	/**
	 * Page slug.
	 *
	 * @return string
	 */
	public function slug(): string {
		return 'trustedlogin-agent-' . $this->agent->ns();
	}

	/**
	 * Adds hooks.
	 *
	 * @return void
	 */
	public function init(): void {
		add_action( 'admin_menu', array( $this, 'menu' ), 100 );
	}

	/**
	 * Adds the page.
	 *
	 * @return void
	 */
	public function menu(): void {
		$ns     = $this->agent->ns();
		$config = $this->agent->config();
		$parent = $config->get_setting( 'menu/slug', null );

		if ( false === $parent ) {
			$parent = '';
		} elseif ( empty( $parent ) ) {
			$parent = (string) apply_filters( 'trustedlogin/' . $ns . '/admin/menu/menu_slug', 'grant-' . $ns . '-access' );
		}

		$capability = current_user_can( $this->agent->grant_capability() ) ? $this->agent->grant_capability() : 'manage_options';

		$hook = add_submenu_page(
			(string) $parent,
			__( 'Agent access', 'trustedlogin' ),
			__( 'Agent access', 'trustedlogin' ),
			$capability,
			$this->slug(),
			array( $this, 'render' )
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( $this, 'load' ) );
		}
	}

	/**
	 * Prepares storage, runs maintenance and handles form posts.
	 *
	 * @return void
	 */
	public function load(): void {
		$storage = $this->agent->storage();

		if ( current_user_can( $this->agent->grant_capability() ) || current_user_can( 'manage_options' ) ) {
			$storage->install();
		}

		$this->agent->registry()->load();
		$this->agent->cron();

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( 'POST' !== $method || empty( $_POST['tl_agent_action'] ) ) {
			return;
		}

		$action   = sanitize_key( wp_unslash( $_POST['tl_agent_action'] ) );
		$grant_id = isset( $_POST['grant_id'] ) ? sanitize_key( wp_unslash( $_POST['grant_id'] ) ) : '';

		if ( 'grant' === $action ) {
			$this->handle_grant();
			return;
		}

		check_admin_referer( 'tl_agent_' . $action . '_' . $grant_id );

		$grants = $this->agent->grants();
		$done   = false;

		switch ( $action ) {
			case 'pause':
				$done = $this->agent->current_user_can_stop() && $grants->pause( $grant_id, 'customer' );
				break;
			case 'end':
				$done = $this->agent->current_user_can_stop() && $grants->end( $grant_id, 'customer' );
				break;
			case 'resume':
				$done = current_user_can( $this->agent->grant_capability() ) && $grants->resume( $grant_id );
				break;
			case 'extend':
				$done = current_user_can( $this->agent->grant_capability() ) && false !== $grants->extend( $grant_id );
				break;
		}

		$this->notice = $done
			? array(
				'type' => 'success',
				'text' => __( 'Done.', 'trustedlogin' ),
			)
			: array(
				'type' => 'error',
				'text' => __( 'That change could not be made. The grant may have changed in the meantime.', 'trustedlogin' ),
			);

		if ( 'end' === $action && $done ) {
			$this->agent->queue_end_notices();
		}
	}

	/**
	 * Handles the Grant button.
	 *
	 * @return void
	 */
	private function handle_grant(): void {
		check_admin_referer( 'tl_agent_grant_' . $this->agent->ns() );

		if ( ! current_user_can( $this->agent->grant_capability() ) ) {
			wp_die( esc_html__( 'You do not have permission to grant agent access.', 'trustedlogin' ), 403 );
		}

		$req = isset( $_POST['tl_req'] ) ? sanitize_text_field( wp_unslash( $_POST['tl_req'] ) ) : '';
		$sig = isset( $_POST['tl_sig'] ) ? sanitize_text_field( wp_unslash( $_POST['tl_sig'] ) ) : '';

		$link = $this->verify_link( $req, $sig );

		if ( is_wp_error( $link ) ) {
			$this->notice = array(
				'type' => 'error',
				'text' => $link->get_error_message(),
			);
			return;
		}

		$ops        = isset( $_POST['operations'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['operations'] ) ) : array();
		$duration   = isset( $_POST['duration'] ) ? absint( $_POST['duration'] ) : DAY_IN_SECONDS;
		$inactivity = isset( $_POST['inactivity'] ) ? absint( $_POST['inactivity'] ) : 1800;

		if ( ! in_array( $duration, self::LENGTHS, true ) ) {
			$duration = DAY_IN_SECONDS;
		}
		if ( ! in_array( $inactivity, self::INACTIVITY, true ) ) {
			$inactivity = 1800;
		}

		$row = $this->agent->grant( $link, $ops, $duration, $inactivity );

		if ( is_wp_error( $row ) ) {
			$this->notice = array(
				'type' => 'error',
				'text' => $row->get_error_message(),
			);
			return;
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => $this->slug(),
					'granted' => $row['id'],
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Fetches the key list and verifies a link.
	 *
	 * @param string $req Payload.
	 * @param string $sig Signature.
	 *
	 * @return array|WP_Error
	 */
	private function verify_link( string $req, string $sig ) {
		$list = $this->agent->keys()->fetch();

		if ( is_wp_error( $list ) ) {
			return new WP_Error( 'keys_unavailable', __( 'This site could not check the request with the support team\'s server. Try again in a few minutes.', 'trustedlogin' ) );
		}

		return Link::verify( $this->agent, $req, $sig, $list, time() );
	}

	/**
	 * Sends an unsigned request to the agent route on this site. The route
	 * refuses it as `bad_request` before reading any grant.
	 *
	 * @return bool Whether the route answered.
	 */
	public function loopback_ok(): bool {
		$url = add_query_arg( array( 'rest_route' => $this->agent->route()->route() ), home_url( '/' ) );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'     => 5,
				'redirection' => 0,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => '{}',
			)
		);

		if ( is_wp_error( $response ) || 400 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}

		$data = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		return is_array( $data ) && isset( $data['code'] ) && 'bad_request' === $data['code'] && false === $data['ok'];
	}

	/**
	 * Renders the page.
	 *
	 * @return void
	 */
	public function render(): void {
		echo '<div class="wrap trustedlogin-agent">';
		echo '<h1>' . esc_html__( 'Agent access', 'trustedlogin' ) . '</h1>';

		if ( $this->notice ) {
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $this->notice['type'] ), esc_html( $this->notice['text'] ) );
		}

		$reason = $this->agent->storage()->unavailable_reason();

		if ( '' !== $reason ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Agent access is not available on this site.', 'trustedlogin' ) . ' ' . esc_html( $reason ) . '</p></div></div>';
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of a signed link; the signature is checked.
		$req = isset( $_GET['tl_req'] ) ? sanitize_text_field( wp_unslash( $_GET['tl_req'] ) ) : '';
		$sig = isset( $_GET['tl_sig'] ) ? sanitize_text_field( wp_unslash( $_GET['tl_sig'] ) ) : '';
		// phpcs:enable

		if ( '' !== $req && null === $this->notice ) {
			$this->render_consent( $req, $sig );
		} elseif ( '' !== $req && 'error' === $this->notice['type'] ) {
			$this->render_consent( $req, $sig );
		}

		$this->render_grants();

		echo '</div>';
	}

	/**
	 * Renders the consent screen.
	 *
	 * @param string $req Payload.
	 * @param string $sig Signature.
	 *
	 * @return void
	 */
	private function render_consent( string $req, string $sig ): void {
		if ( ! current_user_can( $this->agent->grant_capability() ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'You do not have permission to grant agent access.', 'trustedlogin' ) . '</p></div>';
			return;
		}

		$link = $this->verify_link( $req, $sig );

		if ( is_wp_error( $link ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html( $link->get_error_message() ) . '</p></div>';
			return;
		}

		$vendor = (string) $this->agent->config()->get_setting( 'vendor/title', '' );
		$actor  = array(
			'bot'   => __( 'an automated support agent (AI)', 'trustedlogin' ),
			'staff' => __( 'a support team member using an AI agent', 'trustedlogin' ),
			'any'   => __( 'a support team member or an automated support agent (AI)', 'trustedlogin' ),
		);

		echo '<div class="card" style="max-width:780px">';
		echo '<h2>' . esc_html( sprintf( /* translators: %s: vendor name. */ __( '%s is asking for agent access', 'trustedlogin' ), $vendor ) ) . '</h2>';

		if ( ! $this->loopback_ok() ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This site could not reach its own agent address. A security plugin or a host rule may block agent requests. You can still grant access; requests from outside may work.', 'trustedlogin' ) . '</p></div>';
		}

		echo '<p>' . esc_html( sprintf( /* translators: 1: vendor, 2: who. */ __( 'Who will use it: %1$s, on behalf of %2$s.', 'trustedlogin' ), $actor[ $link['actor_type'] ], $vendor ) ) . '</p>';
		echo '<p><strong>' . esc_html__( 'Reason:', 'trustedlogin' ) . '</strong> ' . esc_html( $link['reason'] ) . '<br />';
		echo '<strong>' . esc_html__( 'Support reference:', 'trustedlogin' ) . '</strong> ' . esc_html( $link['reference'] ) . '<br />';
		if ( isset( $link['vendor_website'] ) && is_string( $link['vendor_website'] ) ) {
			echo '<strong>' . esc_html__( 'Requested from:', 'trustedlogin' ) . '</strong> ' . esc_html( $link['vendor_website'] ) . '</p>';
		}

		echo '<form method="post">';
		wp_nonce_field( 'tl_agent_grant_' . $this->agent->ns() );
		echo '<input type="hidden" name="tl_agent_action" value="grant" />';
		echo '<input type="hidden" name="tl_req" value="' . esc_attr( $req ) . '" />';
		echo '<input type="hidden" name="tl_sig" value="' . esc_attr( $sig ) . '" />';

		echo '<h3>' . esc_html__( 'Actions the agent may take (read only)', 'trustedlogin' ) . '</h3><ul>';
		foreach ( $link['operations'] as $name ) {
			$op = $this->agent->registry()->get( $name );
			if ( ! $op ) {
				continue;
			}
			echo '<li><label><input type="checkbox" name="operations[]" value="' . esc_attr( $name ) . '"' . ( $op['sensitive'] ? '' : ' checked="checked"' ) . ' /> <strong>' . esc_html( $op['label'] ) . '</strong></label>';
			echo '<br /><span class="description">' . esc_html( $op['description'] ) . '</span>';
			if ( $op['sensitive'] ) {
				echo '<br /><span class="description" style="color:#b32d2e">' . esc_html( '' !== (string) $op['warning'] ? $op['warning'] : __( 'This action can return sensitive information. It is not selected unless you select it.', 'trustedlogin' ) ) . '</span>';
			}
			foreach ( self::not_secret_reasons( $op['output_schema'] ) as $field => $why ) {
				echo '<br /><span class="description">' . esc_html( sprintf( /* translators: 1: field, 2: reason. */ __( 'Returns %1$s: %2$s', 'trustedlogin' ), $field, $why ) ) . '</span>';
			}
			echo '</li>';
		}
		echo '</ul>';

		$default_length = (int) $link['duration_minutes'] * 60;
		if ( ! in_array( $default_length, self::LENGTHS, true ) ) {
			$default_length = DAY_IN_SECONDS;
		}

		echo '<p><label>' . esc_html__( 'Access lasts', 'trustedlogin' ) . ' <select name="duration">';
		foreach ( self::LENGTHS as $seconds ) {
			echo '<option value="' . esc_attr( (string) $seconds ) . '"' . selected( $seconds, $default_length, false ) . '>' . esc_html( human_time_diff( 0, $seconds ) ) . '</option>';
		}
		echo '</select></label> ';
		echo '<label>' . esc_html__( 'Pause after no activity for', 'trustedlogin' ) . ' <select name="inactivity">';
		foreach ( self::INACTIVITY as $seconds ) {
			echo '<option value="' . esc_attr( (string) $seconds ) . '"' . selected( $seconds, 1800, false ) . '>' . esc_html( human_time_diff( 0, $seconds ) ) . '</option>';
		}
		echo '</select></label></p>';

		echo '<p class="description">' . esc_html( sprintf( /* translators: %s: vendor. */ __( 'The results of the actions you allow are sent to %1$s and read by the AI service it uses. Every request is recorded on this screen, and %2$s keeps its own record. You can pause or end access here at any time.', 'trustedlogin' ), $vendor, $vendor ) ) . '</p>';

		submit_button( __( 'Grant agent access', 'trustedlogin' ) );
		echo '</form></div>';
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
	 * Renders the grants list.
	 *
	 * @return void
	 */
	private function render_grants(): void {
		$grants = $this->agent->grants()->all( 50 );

		echo '<h2>' . esc_html__( 'Grants', 'trustedlogin' ) . '</h2>';

		if ( ! $grants ) {
			echo '<p>' . esc_html__( 'No agent access has been granted on this site.', 'trustedlogin' ) . '</p>';
			return;
		}

		$can_grant = current_user_can( $this->agent->grant_capability() );
		$can_stop  = $this->agent->current_user_can_stop();
		$format    = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Reference', 'trustedlogin' ), __( 'Status', 'trustedlogin' ), __( 'Expires', 'trustedlogin' ), __( 'Calls', 'trustedlogin' ), __( 'Actions allowed', 'trustedlogin' ), '' ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';

		foreach ( $grants as $row ) {
			$status = (string) $row['status'];
			$label  = $status;
			if ( 'ended' === $status && '' !== $row['end_reason'] ) {
				$label .= ' (' . $row['end_reason'] . ')';
			}

			echo '<tr data-grant="' . esc_attr( $row['id'] ) . '">';
			echo '<td>' . esc_html( $row['reference'] ) . '</td>';
			echo '<td class="tl-agent-status">' . esc_html( $label ) . '</td>';
			echo '<td>' . esc_html( wp_date( $format, (int) $row['expires_at'] ) ) . '</td>';
			echo '<td>' . esc_html( $row['call_count'] . ' / ' . $row['call_cap'] ) . '</td>';
			$ops = json_decode( (string) $row['operations'], true );
			echo '<td>' . esc_html( implode( ', ', is_array( $ops ) ? array_keys( $ops ) : array() ) ) . '</td><td>';

			$actions = array();
			if ( 'active' === $status && $can_stop ) {
				$actions['pause'] = __( 'Pause', 'trustedlogin' );
			}
			if ( 'paused' === $status && $can_grant && (int) $row['expires_at'] > time() ) {
				$actions['resume'] = __( 'Resume', 'trustedlogin' );
			}
			if ( 'ended' !== $status && $can_grant ) {
				$actions['extend'] = __( 'Extend', 'trustedlogin' );
			}
			if ( 'ended' !== $status && $can_stop ) {
				$actions['end'] = __( 'End', 'trustedlogin' );
			}

			foreach ( $actions as $action => $text ) {
				echo '<form method="post" style="display:inline">';
				wp_nonce_field( 'tl_agent_' . $action . '_' . $row['id'] );
				echo '<input type="hidden" name="tl_agent_action" value="' . esc_attr( $action ) . '" />';
				echo '<input type="hidden" name="grant_id" value="' . esc_attr( $row['id'] ) . '" />';
				echo '<button type="submit" class="button' . ( 'end' === $action ? ' button-link-delete' : '' ) . '" name="tl_agent_' . esc_attr( $action ) . '">' . esc_html( $text ) . '</button> ';
				echo '</form>';
			}
			echo '</td></tr>';

			echo '<tr><td colspan="6"><details><summary>' . esc_html__( 'Activity', 'trustedlogin' ) . '</summary><table class="widefat"><thead><tr>';
			foreach ( array( __( 'Time', 'trustedlogin' ), __( 'Event', 'trustedlogin' ), __( 'Action', 'trustedlogin' ), __( 'Actor', 'trustedlogin' ), __( 'Result', 'trustedlogin' ) ) as $heading ) {
				echo '<th>' . esc_html( $heading ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $this->agent->ledger()->for_grant( $row['id'], 50 ) as $event ) {
				echo '<tr><td>' . esc_html( wp_date( $format . ':s', (int) $event['created_at'] ) ) . '</td><td>' . esc_html( $event['kind'] ) . '</td><td>' . esc_html( $event['operation'] ) . '</td><td>' . esc_html( trim( $event['actor_type'] . ' ' . $event['actor_id'] ) ) . '</td><td>' . esc_html( $event['result_status'] ) . '</td></tr>';
			}
			echo '</tbody></table>';
			if ( (int) $row['denied_count'] > 0 ) {
				echo '<p>' . esc_html( sprintf( /* translators: %d: count. */ __( '%d more refused requests were counted but not listed.', 'trustedlogin' ), (int) $row['denied_count'] ) ) . '</p>';
			}
			echo '</details></td></tr>';
		}

		echo '</tbody></table>';
	}
}
