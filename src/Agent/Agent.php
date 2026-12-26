<?php
/**
 * Agent access module.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\AgentAccess;
use TrustedLogin\Config;
use TrustedLogin\Cron;
use TrustedLogin\Encryption;
use TrustedLogin\Logging;
use TrustedLogin\Remote;
use TrustedLogin\RevokeLock;
use TrustedLogin\Revoker;
use TrustedLogin\SecurityChecks;
use TrustedLogin\SupportUser;
use TrustedLogin\Utils;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets the vendor's agents call the operations registered on this site,
 * within a grant the customer gives on the Grant Support Access page.
 *
 * Loaded only on PHP 7.2+, WordPress 5.7+ with Ed25519 available. Hooks are
 * added only when the vendor config sets `agent/enabled`.
 */
final class Agent {

	/**
	 * Key of the sealed grant handle in the access-key envelope's metaData.
	 */
	const ENVELOPE_META_KEY = 'tl_agent';

	/**
	 * The largest metadata with only the handle in it that the TrustedLogin
	 * service always keeps, in bytes of PHP's JSON text.
	 */
	const MAX_HANDLE_METADATA = 16384;

	/**
	 * Seconds a run check-in waits for the TrustedLogin service. The service
	 * tries its own database for up to 6 seconds before it answers. A check-in
	 * that gives up sooner can be counted there and fail here.
	 */
	const CHECKIN_TIMEOUT = 7;

	/**
	 * Seconds after which a check-in still pending is taken over: the request
	 * that claimed it stopped.
	 */
	const CHECKIN_STALE = 30;

	/**
	 * Codes with which the TrustedLogin service refuses to count a run. The
	 * vendor's site gets the same code. It waits and tries again after the
	 * first, and reads this site's envelope again after the second.
	 */
	const CHECKIN_REFUSALS = array( 'login_not_confirmed', 'run_not_held' );

	/**
	 * Config.
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Logging.
	 *
	 * @var Logging
	 */
	private $logging;

	/**
	 * Remote.
	 *
	 * @var Remote
	 */
	private $remote;

	/**
	 * Storage.
	 *
	 * @var Storage
	 */
	private $storage;

	/**
	 * Keys.
	 *
	 * @var Keys
	 */
	private $keys;

	/**
	 * Registry.
	 *
	 * @var Registry
	 */
	private $registry;

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private $ledger;

	/**
	 * Grants.
	 *
	 * @var Grants
	 */
	private $grants;

	/**
	 * Guard around operation code.
	 *
	 * @var Guard
	 */
	private $guard;

	/**
	 * Route.
	 *
	 * @var Route
	 */
	private $route;

	/**
	 * Agent parts of the Grant Support Access page.
	 *
	 * @var Screen
	 */
	private $screen;

	/**
	 * Whether this request already ran request-time maintenance.
	 *
	 * @var bool
	 */
	private $maintained = false;

	/**
	 * Grant made for the envelope this request sends, until the TrustedLogin
	 * service has answered.
	 *
	 * @var array|null
	 */
	private $undelivered = null;

	/**
	 * Sealed handle in the envelope this request sends.
	 *
	 * @var string
	 */
	private $sent_handle = '';

	/**
	 * Whether the envelope this request sends lacks the handle of an open
	 * grant.
	 *
	 * @var bool
	 */
	private $is_handle_missing = false;

	/**
	 * Constructor.
	 *
	 * @param Config  $config  Config.
	 * @param Logging $logging Logging.
	 * @param Remote  $remote  Remote.
	 */
	public function __construct( Config $config, Logging $logging, Remote $remote ) {
		$this->config   = $config;
		$this->logging  = $logging;
		$this->remote   = $remote;
		$this->storage  = new Storage( $config->ns() );
		$this->keys     = new Keys( $config, $this->storage );
		$this->registry = new Registry( $config->ns(), new Builtins(), $logging );
		$this->ledger   = new Ledger( $this->storage );
		$this->grants   = new Grants( $this->storage, $this->ledger );
		$this->guard    = new Guard();
		$this->route    = new Route( $this );
		$this->screen   = new Screen( $this );
	}

	/**
	 * Whether the vendor turned agents on.
	 *
	 * @return bool
	 */
	public function enabled(): bool {
		return true === $this->config->get_setting( 'agent/enabled', false );
	}

	/**
	 * Adds hooks when agents are enabled.
	 *
	 * @return void
	 */
	public function init(): void {
		if ( ! $this->enabled() ) {
			return;
		}

		AgentAccess::add_copy( $this->ns(), $this );

		// Each copy of the SDK, for the one that acts for them all.
		add_filter( 'trustedlogin/' . $this->ns() . '/agent/can_read', array( new Description( $this->config ), 'add' ), 5 );

		add_action( 'rest_api_init', array( $this, 'rest_api_init' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 3 );
		add_filter( 'trustedlogin/' . $this->ns() . '/envelope/meta', array( $this, 'envelope_meta' ), 20 );
		// Before Cron::revoke(), also the one of another copy of the SDK: it can wait for the service.
		add_action( 'trustedlogin/' . $this->ns() . '/access/revoke', array( $this, 'on_revoke' ), 0, 2 );
		add_action( 'trustedlogin/' . $this->ns() . '/secret/synced', array( $this, 'on_envelope_taken' ) );
		add_action( 'delete_user', array( $this, 'on_user_deleted' ) );
		// Remove on a site's Users screen, and Delete in Network Admin for each site of the user.
		add_action( 'remove_user_from_blog', array( $this, 'on_user_deleted' ) );

		$this->screen->init();
	}

	/**
	 * Whether this copy of the SDK makes the agent grants of its namespace,
	 * shows them and answers the calls. The other copies only end them.
	 *
	 * @return bool
	 */
	public function is_owner(): bool {
		return AgentAccess::get_owner( $this->ns() ) === $this;
	}

	/**
	 * Registers operations and the route.
	 *
	 * @return void
	 */
	public function rest_api_init(): void {
		if ( ! $this->is_owner() ) {
			return;
		}

		$this->registry->load();
		$this->route->register();
	}

	/**
	 * Namespace.
	 *
	 * @return string
	 */
	public function ns(): string {
		return $this->config->ns();
	}

	/**
	 * Config.
	 *
	 * @return Config
	 */
	public function config(): Config {
		return $this->config;
	}

	/**
	 * Storage.
	 *
	 * @return Storage
	 */
	public function storage(): Storage {
		return $this->storage;
	}

	/**
	 * Keys.
	 *
	 * @return Keys
	 */
	public function keys(): Keys {
		return $this->keys;
	}

	/**
	 * Registry.
	 *
	 * @return Registry
	 */
	public function registry(): Registry {
		return $this->registry;
	}

	/**
	 * Ledger.
	 *
	 * @return Ledger
	 */
	public function ledger(): Ledger {
		return $this->ledger;
	}

	/**
	 * Grants.
	 *
	 * @return Grants
	 */
	public function grants(): Grants {
		return $this->grants;
	}

	/**
	 * Guard around operation code.
	 *
	 * @return Guard
	 */
	public function guard(): Guard {
		return $this->guard;
	}

	/**
	 * Agent parts of the Grant Support Access page.
	 *
	 * @return Screen
	 */
	public function screen(): Screen {
		return $this->screen;
	}

	/**
	 * Route.
	 *
	 * @return Route
	 */
	public function route(): Route {
		return $this->route;
	}

	/**
	 * Meta capability that allows granting agent access.
	 *
	 * @return string
	 */
	public function grant_capability(): string {
		return 'trustedlogin_' . $this->ns() . '_grant_agent_access';
	}

	/**
	 * Maps the grant capability, and only it. No support login has it,
	 * whatever its role: only the customer allows agent access.
	 *
	 * @param string[] $caps    Primitive caps.
	 * @param string   $cap     Requested cap.
	 * @param int      $user_id User.
	 *
	 * @return string[]
	 */
	public function map_meta_cap( $caps, $cap, $user_id ) {
		if ( $cap !== $this->grant_capability() ) {
			return $caps;
		}

		if ( self::is_support_user( (int) $user_id ) ) {
			return array( 'do_not_allow' );
		}

		/**
		 * Filters the primitive capability required to grant agent access.
		 * Pausing and ending stay open to `manage_options` either way.
		 *
		 * @since 1.13.0
		 *
		 * @param string $capability Default `manage_options`.
		 */
		return array( (string) apply_filters( 'trustedlogin/' . $this->ns() . '/agent/grant_capability', 'manage_options' ) );
	}

	/**
	 * Whether the current user may pause or end grants.
	 *
	 * @return bool
	 */
	public function current_user_can_stop(): bool {
		return current_user_can( $this->grant_capability() ) || current_user_can( 'manage_options' );
	}

	/**
	 * Who the vendor lets use agent grants made on the Grant form: `staff`,
	 * `bot` or `any`, from the `agent/actors` setting.
	 *
	 * @return string
	 */
	public function actor_policy(): string {
		$actors = $this->config->get_setting( 'agent/actors', 'any' );

		return in_array( $actors, array( 'staff', 'bot', 'any' ), true ) ? $actors : 'any';
	}

	/**
	 * Creates the agent tables at the first grant, or migrates them.
	 *
	 * @return true|WP_Error
	 */
	public function setup_storage() {
		$reason = $this->storage->install();

		if ( '' !== $reason || ! $this->storage->ready() ) {
			return new WP_Error( 'not_configured', '' !== $reason ? $reason : $this->storage->unavailable_reason() );
		}

		$this->storage->remember_copy();
		$this->screen->remember_page();

		return true;
	}

	/**
	 * Runs an operation inside the guard.
	 *
	 * @param array $op    Operation.
	 * @param Grant $grant Grant.
	 * @param array $input Validated input.
	 *
	 * @return array{ok: bool, value?: mixed, json?: string, error?: string}
	 */
	public function run_operation( array $op, Grant $grant, array $input ): array {
		$encoded = null;
		$error   = '';

		$this->guard->start();
		try {
			$allowed = call_user_func( $op['permission'], $grant, $input );
			if ( true === $allowed ) {
				$result  = call_user_func( $op['execute'], $grant, $input );
				$encoded = Registry::prepare_output( $op, $result );
				if ( is_wp_error( $encoded ) ) {
					$error   = ( is_wp_error( $result ) ? 'vendor:' : '' ) . $encoded->get_error_code();
					$encoded = null;
				}
			} else {
				$error = 'permission:' . ( is_wp_error( $allowed ) ? $allowed->get_error_code() : 'denied' );
			}
		} catch ( \Throwable $e ) {
			$error = 'exception';
		} finally {
			$this->guard->stop();
		}

		if ( '' !== $this->guard->failure() ) {
			$error = 'guard:' . $this->guard->failure();
		}

		if ( '' !== $error || null === $encoded ) {
			return array(
				'ok'    => false,
				'error' => '' === $error ? 'no_output' : $error,
			);
		}

		return array(
			'ok'    => true,
			'value' => $encoded['value'],
			'json'  => $encoded['json'],
		);
	}

	/**
	 * Database-only maintenance run by each authenticated agent request.
	 *
	 * @return void
	 */
	public function maintain_on_request(): void {
		if ( $this->maintained ) {
			return;
		}
		$this->maintained = true;

		$this->storage->purge( 100 );
		$this->grants->reconcile( 50 );
	}

	/**
	 * Maintenance from {@see Cron::maintain_agent_access()} and the grant
	 * screen: migrate the tables when needed, end grants whose support login is
	 * gone, reconcile, purge, and email the admin about ended grants.
	 *
	 * @return void
	 */
	public function cron(): void {
		if ( ! $this->storage->installed() ) {
			return;
		}

		$this->storage->install();
		$this->storage->remember_copy();

		foreach ( $this->grants->open_support_ids() as $support_id ) {
			$this->check_support_login( $support_id );
		}

		if ( ! $this->storage->ready() ) {
			return;
		}

		$this->storage->purge( 100 );
		$this->grants->reconcile( 50 );
		$this->send_end_emails();
	}

	/**
	 * Emails the admin who granted access, once, when a grant ends. The site's
	 * admin address gets it when a support login made the grant. A grant
	 * that was replaced or never reached the vendor gets no email. The
	 * TrustedLogin service has no endpoint for agent end notices, so the
	 * vendor learns of the end at its next call.
	 *
	 * @param int $limit Grants per pass.
	 *
	 * @return int Emails sent.
	 */
	public function send_end_emails( int $limit = 10 ): int {
		$sent   = 0;
		$vendor = (string) $this->config->get_setting( 'vendor/title', '' );
		$site   = wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		foreach ( $this->grants->unemailed( $limit ) as $row ) {
			if ( ! $this->grants->claim_email( (string) $row['id'] ) || 'replaced' === $row['end_reason'] ) {
				continue;
			}

			$user        = get_userdata( (int) $row['created_by'] );
			$is_customer = $user && is_email( $user->user_email ) && ! self::is_support_user( $user->ID );
			$to          = $is_customer ? $user->user_email : (string) get_option( 'admin_email' );

			/* translators: 1: site name, 2: vendor name. */
			$subject = sprintf( __( '[%1$s] AI agent access for %2$s has ended', 'trustedlogin' ), $site, $vendor );

			$lines = array(
				/* translators: 1: vendor name, 2: site address, 3: date and time. */
				sprintf( __( 'AI agent access for %1$s on %2$s ended on %3$s.', 'trustedlogin' ), $vendor, home_url(), wp_date( $format, (int) $row['ended_at'] ) ),
				/* translators: %s: why access ended. */
				sprintf( __( 'Reason: %s', 'trustedlogin' ), self::end_reason_text( (string) $row['end_reason'] ) ),
				/* translators: %d: number of calls. */
				sprintf( _n( '%d call was made.', '%d calls were made.', (int) $row['call_count'], 'trustedlogin' ), (int) $row['call_count'] ),
			);

			if ( '' !== (string) $row['reference'] ) {
				/* translators: %s: support reference. */
				$lines[] = sprintf( __( 'Support reference: %s', 'trustedlogin' ), $row['reference'] );
			}

			/* translators: %s: page address. */
			$lines[] = sprintf( __( 'Every call is listed in the call log on the support access page: %s', 'trustedlogin' ), $this->screen->page_url() );

			if ( wp_mail( $to, $subject, implode( "\n\n", $lines ) ) ) {
				++$sent;
			} else {
				$this->grants->retry_email( (string) $row['id'] );
			}
		}

		return $sent;
	}

	/**
	 * Whether a user is a TrustedLogin support login, of this vendor or
	 * another one.
	 *
	 * @param int $user_id User.
	 *
	 * @return bool
	 */
	public static function is_support_user( int $user_id ): bool {
		$keys = array_keys( (array) get_user_meta( $user_id ) );

		foreach ( preg_grep( '/^tl_.+_site_hash$/D', $keys ) as $key ) {
			if ( in_array( substr( $key, 0, -strlen( 'site_hash' ) ) . 'id', $keys, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * End reason for access that a user ends on this site.
	 *
	 * @param int $user_id User.
	 *
	 * @return string
	 */
	public static function end_reason_of( int $user_id ): string {
		return self::is_support_user( $user_id ) ? 'support login' : 'customer';
	}

	/**
	 * Plain words for an end reason.
	 *
	 * @param string $reason End reason.
	 *
	 * @return string
	 */
	public static function end_reason_text( string $reason ): string {
		$texts = array(
			'customer'             => __( 'an administrator of this site ended it', 'trustedlogin' ),
			'support login'        => __( 'a support login on this site ended it', 'trustedlogin' ),
			'expired'              => __( 'the time allowed ran out', 'trustedlogin' ),
			'call cap'             => __( 'all allowed calls were used', 'trustedlogin' ),
			'admission limit'      => __( 'all allowed requests were used', 'trustedlogin' ),
			'support access ended' => __( 'support access ended', 'trustedlogin' ),
			'vendor end'           => __( 'the support team ended it', 'trustedlogin' ),
			'replaced'             => __( 'new agent access replaced it', 'trustedlogin' ),
			'delivery failed'      => __( 'it could not be sent to the support team', 'trustedlogin' ),
			'vendor key revoked'   => __( 'the support team\'s signing key was revoked', 'trustedlogin' ),
		);

		return $texts[ $reason ] ?? $reason;
	}

	/**
	 * Delivery for this environment.
	 *
	 * @return Delivery
	 */
	public function delivery(): Delivery {
		if ( in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
			$delivery = new LocalDelivery( $this->keys->vendor_website() );
		} else {
			$delivery = new UnavailableDelivery();
		}

		/**
		 * Filters how a sealed grant reaches the vendor.
		 *
		 * @since 1.13.0
		 *
		 * @param Delivery $delivery Delivery.
		 */
		$filtered = apply_filters( 'trustedlogin/' . $this->ns() . '/agent/delivery', $delivery );

		return $filtered instanceof Delivery ? $filtered : $delivery;
	}

	/**
	 * Why request links cannot be used on this site, for the customer. A grant
	 * from a link needs a way to the vendor of its own.
	 *
	 * @return string Empty when they can.
	 */
	public function link_problem(): string {
		$delivery = $this->delivery();

		return $delivery instanceof UnavailableDelivery ? $delivery->deliver( '', '' )->get_error_message() : '';
	}

	/**
	 * The support login a new agent grant lives with: its identifier and
	 * expiry, or null when there is no active support login.
	 *
	 * @return array{id: string, expires_at: int}|null
	 */
	public function active_support(): ?array {
		$support_user = new SupportUser( $this->config, $this->logging );
		$user         = $support_user->get_first();

		if ( ! $user ) {
			return null;
		}

		$id      = $support_user->get_user_identifier( $user );
		$expires = (int) $support_user->get_expiration( $user );

		if ( is_wp_error( $id ) || ! $id || $expires <= time() ) {
			return null;
		}

		return array(
			'id'         => (string) $id,
			'expires_at' => $expires,
		);
	}

	/**
	 * Checks a run in with the TrustedLogin service, once, from this site, as
	 * a support login does ({@see SecurityChecks::check_approved_identifier()}).
	 * The vendor read this site's envelope to start the run, which held one
	 * login at the service; the check-in is where the service counts it.
	 *
	 * Only a grant made with support access checks in. A grant from a request
	 * link reaches the vendor without an envelope read, so nothing is held.
	 *
	 * Runs are known by the SHA-256 of their ID, here and at the service. The
	 * grant row holds the run that checks in now or did last, and the call log
	 * every run that did. The claim is one conditional write: one request
	 * checks in, and a first call of the same run arriving meanwhile is told
	 * to wait.
	 *
	 * @param array $grant Grant row.
	 * @param array $actor Actor claim, with `type`, `id` and `run`.
	 *
	 * @return string Empty when the call may go on; `busy` while another
	 *                request checks the run in; one of CHECKIN_REFUSALS when
	 *                the service has no login to count for the run;
	 *                `checkin_failed` when it could not be reached or refused
	 *                for another reason.
	 */
	public function check_in_run( array $grant, array $actor ): string {
		global $wpdb;

		if ( '' === (string) $grant['support_id'] || ! empty( $grant['request_id'] ) ) {
			return '';
		}

		$run     = hash( 'sha256', (string) $actor['run'] );
		$event   = 'checkin:' . $run;
		$is_last = $run === (string) $grant['checkin_run'] && 'done' === (string) $grant['checkin_state'];

		if ( $is_last || $this->ledger->has( (string) $grant['id'], $event ) ) {
			return '';
		}

		$table = $this->storage->table( 'grants' );
		$now   = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Single-statement conditional writes on the agent table.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET checkin_run = %s, checkin_state = 'pending', checkin_at = %d WHERE id = %s AND NOT ( checkin_run = %s AND ( checkin_state = 'done' OR ( checkin_state = 'pending' AND checkin_at > %d ) ) )",
				$run,
				$now,
				$grant['id'],
				$run,
				$now - self::CHECKIN_STALE
			)
		);

		if ( 1 !== $claimed ) {
			$row  = $this->grants->get( (string) $grant['id'] );
			$done = $row && $run === (string) $row['checkin_run'] && 'done' === (string) $row['checkin_state'];
			return $done ? '' : 'busy';
		}

		$checked = $this->send_check_in( (string) $grant['support_id'], $run );

		if ( is_wp_error( $checked ) ) {
			$code = $checked->get_error_code();

			$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET checkin_state = '' WHERE id = %s AND checkin_run = %s AND checkin_state = 'pending'", $grant['id'], $run ) );
			$this->logging->log( 'Agent run check-in failed: ' . $code, __METHOD__, 'error' );
			return in_array( $code, self::CHECKIN_REFUSALS, true ) ? $code : 'checkin_failed';
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET checkin_state = 'done', checkin_at = %d WHERE id = %s AND checkin_run = %s AND checkin_state = 'pending'", time(), $grant['id'], $run ) );
		// phpcs:enable

		$this->ledger->write(
			(string) $grant['id'],
			'checkin',
			$event,
			array(
				'actor_type'        => (string) $actor['type'],
				'actor_id'          => (string) $actor['id'],
				'run_id'            => (string) $actor['run'],
				'actor_approved_by' => Route::approved_by( $actor ),
				'result_status'     => 'checked_in',
			)
		);

		return '';
	}

	/**
	 * Sends the check-in for the support login a grant lives with, with the
	 * body a support login sends and the run. A service that knows no runs
	 * ignores the run.
	 *
	 * @param string $support_id Support login identifier.
	 * @param string $run        SHA-256 of the run ID, in hex.
	 *
	 * @return true|WP_Error
	 */
	private function send_check_in( string $support_id, string $run ) {
		$secret_id = ( new SupportUser( $this->config, $this->logging ) )->get_secret_id( $support_id );

		if ( ! is_string( $secret_id ) || '' === $secret_id ) {
			return is_wp_error( $secret_id ) ? $secret_id : new WP_Error( 'no_support_login', 'The support login this grant lives with is gone.' );
		}

		$user_agent = Utils::get_user_agent( 255 );

		$response = $this->remote->send(
			'sites/' . $secret_id . '/' . SecurityChecks::VERIFY_SUPPORT_AGENT_ENDPOINT,
			array(
				'timestamp'  => time(),
				// The service requires one.
				'user_agent' => '' === $user_agent ? 'TrustedLogin agent' : $user_agent,
				'user_ip'    => Utils::get_ip(),
				'site_url'   => get_site_url(),
				'kind'       => 'agent_run',
				'run'        => $run,
			),
			'POST',
			array(),
			self::CHECKIN_TIMEOUT
		);

		$answer = 409 === (int) wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		$code   = is_array( $answer ) && isset( $answer['code'] ) ? $answer['code'] : '';

		if ( in_array( $code, self::CHECKIN_REFUSALS, true ) ) {
			return new WP_Error( $code, 'The TrustedLogin service has no login to count for this run.' );
		}

		$handled = $this->remote->handle_response( $response );

		return is_wp_error( $handled ) ? $handled : true;
	}

	/**
	 * Why the vendor's Connector refuses to call this site, for the customer.
	 * It calls only over HTTPS on two ports, checks that the site and WordPress
	 * share a host, and takes no other characters in it. It reads a host that
	 * ends in a number as an IP address in an unusual form.
	 *
	 * @return string Empty when the Connector can call this site.
	 */
	public function address_problem(): string {
		$site      = Codec::site_audience();
		$wordpress = Codec::normalize_audience( get_site_url() );
		$host      = (string) wp_parse_url( $site, PHP_URL_HOST );

		if ( 0 !== strpos( $site, 'https://' ) ) {
			/* translators: %s: site address. */
			return sprintf( __( 'AI agents can only reach a site with an address that starts with https://. The address of this site is %s.', 'trustedlogin' ), $site );
		}

		if ( (string) wp_parse_url( $wordpress, PHP_URL_HOST ) !== $host ) {
			/* translators: 1: site address, 2: WordPress address. */
			return sprintf( __( 'AI agents need the site and WordPress to be on the same domain. Here they are %1$s and %2$s. If you can also log in at %1$s, grant access from there.', 'trustedlogin' ), $site, $wordpress );
		}

		if ( ! preg_match( '/^[a-z0-9.-]+$|^\[[0-9a-f:.]+\]$/', $host ) ) {
			/* translators: %s: site address. */
			return sprintf( __( 'AI agents can only reach a domain made of the letters a to z, numbers, dots and hyphens. The address of this site is %s.', 'trustedlogin' ), $site );
		}

		$is_ip = false !== filter_var( trim( $host, '[]' ), FILTER_VALIDATE_IP );

		if ( ! $is_ip && preg_match( '/(?:^|\.)(?:\d+|0x[0-9a-f]*)?$/', $host ) ) {
			/* translators: %s: site address. */
			return sprintf( __( 'AI agents can\'t reach a domain that ends in a dot or a number. The address of this site is %s.', 'trustedlogin' ), $site );
		}

		// The audience leaves out port 443.
		if ( ! in_array( (int) wp_parse_url( $site, PHP_URL_PORT ), array( 0, 8080 ), true ) ) {
			/* translators: %s: site address. */
			return sprintf( __( 'AI agents can only reach a site on port 443 or 8080. The address of this site is %s.', 'trustedlogin' ), $site );
		}

		return '';
	}

	/**
	 * Why agent access cannot be offered on this site.
	 *
	 * @return WP_Error|null Null when it can.
	 */
	public function offer_error(): ?WP_Error {
		if ( ! $this->ai_provider() ) {
			$this->logging->log( 'Agent access is not offered. Set `agent/ai_provider` to the name and the privacy page of the AI service that reads the results.', __METHOD__, 'error' );

			return new WP_Error( 'no_ai_provider', __( 'The support team has not said which AI service reads the results.', 'trustedlogin' ) );
		}

		$problem = $this->address_problem();

		return '' === $problem ? null : new WP_Error( 'site_address', $problem );
	}

	/**
	 * The AI service that reads the results, from the `agent/ai_provider`
	 * setting.
	 *
	 * @return array{name: string, privacy_url: string}|null Null when the vendor names none.
	 */
	public function ai_provider(): ?array {
		$setting = $this->config->get_setting( 'agent/ai_provider' );
		$name    = is_array( $setting ) ? trim( (string) ( $setting['name'] ?? '' ) ) : '';

		return '' === $name ? null : array(
			'name'        => $name,
			'privacy_url' => esc_url_raw( (string) ( $setting['privacy_url'] ?? '' ), array( 'https', 'http' ) ),
		);
	}

	/**
	 * Names of the operations that the current user can allow.
	 *
	 * @return string[]
	 */
	public function offered_operations(): array {
		return array_map( 'strval', array_keys( array_filter( $this->registry->all(), array( __CLASS__, 'may_allow' ) ) ) );
	}

	/**
	 * Whether the current user can allow an operation. Code of the vendor can
	 * read the tables of the whole network, so on a network only its
	 * administrators allow an operation that runs some.
	 *
	 * @param array $op Operation.
	 *
	 * @return bool
	 */
	private static function may_allow( array $op ): bool {
		return ! is_multisite() || ! $op['has_vendor_code'] || is_super_admin();
	}

	/**
	 * Validated operation list and their definitions for delivery.
	 *
	 * @param string[] $operations Requested names.
	 *
	 * @return array{0: array, 1: array}|WP_Error Map of name to hash, and definitions.
	 */
	private function operation_map( array $operations ) {
		$map  = array();
		$defs = array();

		foreach ( array_values( array_unique( $operations ) ) as $name ) {
			$op = $this->registry->get( (string) $name );
			if ( ! $op || ! self::may_allow( $op ) ) {
				return new WP_Error( 'unknown_operation', __( 'This site no longer offers one of the requested actions.', 'trustedlogin' ) );
			}
			$map[ $name ]  = $op['hash'];
			$defs[ $name ] = $this->operation_def( $op, $op['hash'] );
		}

		if ( ! $map ) {
			return new WP_Error( 'no_operations', __( 'Choose at least one action to allow.', 'trustedlogin' ) );
		}

		return array( $map, $defs );
	}

	/**
	 * What the customer read when allowing access, for the `grant` event. The
	 * vendor can change the words later.
	 *
	 * @param array  $map    Name => hash of the allowed operations.
	 * @param string $actors Who may use the access.
	 *
	 * @return array
	 */
	private function consent_record( array $map, string $actors ): array {
		$operations = array();

		foreach ( $map as $name => $hash ) {
			$op = $this->registry->get( (string) $name );

			$operations[ $name ] = array(
				'description' => (string) $op['description'],
				'hash'        => $hash,
				'label'       => (string) $op['label'],
				'origin'      => (string) $op['origin'],
				'reads'       => $op['reads'],
				'sensitive'   => $op['sensitive'],
				'warning'     => (string) $op['warning'],
			);
		}

		$provider = $this->ai_provider();

		return array(
			'actor_policy' => $actors,
			'ai_provider'  => $provider ? $provider['name'] : '',
			'operations'   => $operations,
		);
	}

	/**
	 * What the vendor is told about one operation.
	 *
	 * @param array  $op   Registered operation.
	 * @param string $hash Hash the grant holds for it.
	 *
	 * @return \stdClass
	 */
	private function operation_def( array $op, string $hash ): \stdClass {
		$def               = new \stdClass();
		$def->description  = (string) $op['description'];
		$def->hash         = $hash;
		$def->input_schema = Codec::schema_value( $op['input_schema'] );
		$def->label        = (string) $op['label'];
		$def->sensitive    = (bool) $op['sensitive'];

		return $def;
	}

	/**
	 * Fetches the vendor key list and returns the active key to pin.
	 *
	 * @return array{id: string, public_key: string}|WP_Error
	 */
	private function active_key() {
		$key_list = $this->keys->fetch();

		if ( is_wp_error( $key_list ) ) {
			return new WP_Error( 'keys_unavailable', __( 'This site could not get the support team\'s signing key. Try again in a few minutes.', 'trustedlogin' ) );
		}

		foreach ( $key_list['keys'] as $id => $key ) {
			if ( 'active' === $key['status'] ) {
				return array(
					'id'         => (string) $id,
					'public_key' => (string) $key['public_key'],
				);
			}
		}

		return new WP_Error( 'no_active_key', __( 'The support team has no active signing key.', 'trustedlogin' ) );
	}

	/**
	 * Whether the vendor publishes a signing key that a new grant can use. It
	 * does not when its Connector has no agent access.
	 *
	 * @return bool
	 */
	public function has_active_key(): bool {
		$key = $this->active_key();

		if ( is_wp_error( $key ) ) {
			$this->logging->log( 'Agent access is not offered: ' . $key->get_error_message() . ' ' . $this->keys->list_url(), __METHOD__, 'error' );
		}

		return ! is_wp_error( $key );
	}

	/**
	 * When a grant from a request link ends: with support access, or after 24
	 * hours without it. Never later than the link asks for, or than 72 hours
	 * from now.
	 *
	 * @param array                                   $link    Verified link payload.
	 * @param array{id: string, expires_at: int}|null $support Active support login.
	 *
	 * @return int
	 */
	public static function link_expiry( array $link, ?array $support ): int {
		return min(
			$support ? $support['expires_at'] : time() + DAY_IN_SECONDS,
			time() + (int) $link['duration_minutes'] * MINUTE_IN_SECONDS,
			time() + Grants::MAX_SECONDS
		);
	}

	/**
	 * Mints a grant from a verified request link. It lives with the active
	 * support login when there is one. A grant that cannot be delivered is
	 * ended.
	 *
	 * @param array    $link       Verified link payload.
	 * @param string[] $operations Operations the customer ticked.
	 * @param int      $inactivity Seconds.
	 *
	 * @return array|WP_Error Grant row.
	 */
	public function grant( array $link, array $operations, int $inactivity ) {
		$problem = $this->link_problem();

		if ( '' !== $problem ) {
			return new WP_Error( 'delivery_unavailable', $problem );
		}

		$refused = $this->offer_error();

		if ( $refused ) {
			return $refused;
		}

		$ready = $this->setup_storage();

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$ops = $this->operation_map( array_intersect( $link['operations'], $operations ) );

		if ( is_wp_error( $ops ) ) {
			return $ops;
		}

		$support = $this->active_support();

		$row = $this->grants->mint(
			array(
				'request_id'         => $link['request_id'],
				'run_ref'            => $link['run_ref'],
				'support_id'         => $support ? $support['id'] : '',
				'reference'          => $link['reference'],
				'actor_policy'       => $link['actor_type'],
				'operations'         => $ops[0],
				'record'             => $this->consent_record( $ops[0], $link['actor_type'] ),
				'key_id'             => $link['key_id'],
				'key_pub'            => $link['key_pub'],
				'expires_at'         => self::link_expiry( $link, $support ),
				'inactivity_seconds' => $inactivity,
				'created_by'         => get_current_user_id(),
			)
		);

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$delivered = $this->deliver( $row, $ops[1] );

		if ( is_wp_error( $delivered ) ) {
			$this->end_undelivered( $row );
			return $delivered;
		}

		return $row;
	}

	/**
	 * Mints the agent grant chosen on the Grant form for the active support
	 * login. It ends with that login, and after 72 hours at most.
	 *
	 * @param string[] $operations Operations the customer ticked.
	 * @param int      $inactivity Seconds.
	 *
	 * @return array|WP_Error Grant row.
	 */
	public function grant_with_support( array $operations, int $inactivity ) {
		$refused = $this->offer_error();

		if ( $refused ) {
			return $refused;
		}

		$support = $this->active_support();

		if ( ! $support ) {
			return new WP_Error( 'no_support_access', __( 'Support access is not active.', 'trustedlogin' ) );
		}

		$ready = $this->setup_storage();

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		$this->registry->load();

		$ops = $this->operation_map( $operations );

		if ( is_wp_error( $ops ) ) {
			return $ops;
		}

		$key = $this->active_key();

		if ( is_wp_error( $key ) ) {
			return $key;
		}

		$row = $this->grants->mint(
			array(
				'request_id'         => '',
				'run_ref'            => '',
				'support_id'         => $support['id'],
				'reference'          => '',
				'actor_policy'       => $this->actor_policy(),
				'operations'         => $ops[0],
				'record'             => $this->consent_record( $ops[0], $this->actor_policy() ),
				'key_id'             => $key['id'],
				'key_pub'            => $key['public_key'],
				'expires_at'         => $support['expires_at'],
				'inactivity_seconds' => $inactivity,
				'created_by'         => get_current_user_id(),
			)
		);

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$sealed = $this->seal_handle( $row );

		if ( is_wp_error( $sealed ) ) {
			$this->end_undelivered( $row );
			return $sealed;
		}

		return $row;
	}

	/**
	 * Ends the grant this request made, because the TrustedLogin service did
	 * not take the envelope that carries it. An earlier grant stays open: the
	 * service still has its envelope.
	 *
	 * @return void
	 */
	public function on_envelope_refused(): void {
		if ( $this->undelivered ) {
			$this->end_undelivered( $this->undelivered );
			$this->undelivered = null;
		}
	}

	/**
	 * Reads the answer to the envelope. The TrustedLogin service leaves out
	 * metadata that is too large, and then names the fields it kept in
	 * `metaDataKept`. A copy of the SDK from before agent access can be the one
	 * that sends the envelope, and it does not know that field.
	 *
	 * @param array $response Response.
	 * @param array $args     Request.
	 *
	 * @return array The response as it came.
	 */
	public function on_service_answer( $response, $args ) {
		$is_envelope = isset( $args['body'] ) && is_string( $args['body'] ) && false !== strpos( $args['body'], $this->sent_handle );
		$answer      = $is_envelope ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		$kept        = is_array( $answer ) && isset( $answer['metaDataKept'] ) ? $answer['metaDataKept'] : null;

		if ( is_array( $kept ) && ! in_array( self::ENVELOPE_META_KEY, $kept, true ) ) {
			$this->end_unreachable( __( 'TrustedLogin could not store the AI agent access, so agents can\'t use this site. Support access works. You can allow the agent again later.', 'trustedlogin' ) );
		}

		return $response;
	}

	/**
	 * Ends the agent access of the support login, because the TrustedLogin
	 * service has its envelope without the handle. The vendor can't start a
	 * run on this site then, also not with an earlier grant.
	 *
	 * @param string $text What the customer reads.
	 *
	 * @return void
	 */
	private function end_unreachable( string $text ): void {
		$this->on_envelope_refused();

		$support = $this->active_support();

		if ( $support ) {
			$this->grants->end_with_support( $support['id'], 0, 'delivery failed' );
		}

		$this->screen->flash( 'error', $text );
	}

	/**
	 * Ends a grant the vendor never got. No email is sent for it.
	 *
	 * @param array $row Grant row.
	 *
	 * @return void
	 */
	private function end_undelivered( array $row ): void {
		$this->grants->end( (string) $row['id'], 'delivery failed' );
		$this->grants->claim_email( (string) $row['id'] );
	}

	/**
	 * Ends the earlier grants of the support login once the TrustedLogin
	 * service has the envelope with the grant this request made, or all of
	 * them when the envelope has no handle.
	 *
	 * @return void
	 */
	public function on_envelope_taken(): void {
		if ( $this->is_handle_missing ) {
			$this->is_handle_missing = false;
			$this->end_unreachable( __( 'AI agent access ended, because this site could not send it to the support team again. Support access works. You can allow the agent again.', 'trustedlogin' ) );
		}

		if ( $this->undelivered ) {
			$this->grants->replace_for_support( (string) $this->undelivered['support_id'], (string) $this->undelivered['id'] );
			$this->undelivered = null;
		}
	}

	/**
	 * Adds the sealed handle of the support login's open agent grant to the
	 * access-key envelope, minting the grant first when the customer ticked
	 * the agent option on the Grant form. The TrustedLogin service stores
	 * and signs the envelope; only the vendor can open the handle.
	 *
	 * @param mixed $metadata Envelope metaData.
	 *
	 * @return mixed
	 */
	public function envelope_meta( $metadata ) {
		$this->undelivered       = null;
		$this->is_handle_missing = false;

		if ( ! is_array( $metadata ) || ! $this->is_owner() ) {
			return $metadata;
		}

		$support = $this->active_support();

		if ( ! $support ) {
			return $metadata;
		}

		$fields = $this->posted_grant_fields();

		if ( null !== $fields ) {
			$created = $this->grant_with_support( $fields['operations'], $fields['inactivity'] );

			if ( is_wp_error( $created ) ) {
				$this->logging->log( 'Agent access was not created: ' . $created->get_error_code(), __METHOD__, 'error' );
				/* translators: %s: the reason. */
				$this->screen->flash( 'error', sprintf( __( 'AI agent access was not added: %s', 'trustedlogin' ), $created->get_error_message() ) );
			} else {
				$this->undelivered = $created;
			}
		}

		if ( ! $this->storage->installed() ) {
			return $metadata;
		}

		$problem = $this->storage->install();
		$row     = $this->undelivered ?? $this->grants->open_for_support( $support['id'] );

		if ( ! $row ) {
			return $metadata;
		}

		$this->registry->load();
		$sealed = '' === $problem ? $this->seal_handle( $row ) : new WP_Error( 'not_configured', $problem );

		if ( is_wp_error( $sealed ) ) {
			$this->logging->log( 'Agent grant handle not added to the envelope: ' . $sealed->get_error_code(), __METHOD__, 'error' );
			$this->is_handle_missing = true;
			return $metadata;
		}

		$metadata[ self::ENVELOPE_META_KEY ] = $sealed;

		$this->sent_handle = $sealed;
		add_filter( 'http_response', array( $this, 'on_service_answer' ), 10, 2 );

		return $metadata;
	}

	/**
	 * The agent fields of the Grant form's AJAX request, when the customer
	 * ticked the agent option and may grant agent access.
	 *
	 * @return array{operations: string[], inactivity: int}|null
	 */
	private function posted_grant_fields(): ?array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce is checked here.
		if ( ! wp_doing_ajax() || empty( $_POST['tl_agent'] ) || ! is_array( $_POST['tl_agent'] ) ) {
			return null;
		}

		$nonce_ok = (bool) check_ajax_referer( 'tl_nonce-' . get_current_user_id(), '_nonce', false );

		if ( ! $nonce_ok || ! current_user_can( $this->grant_capability() ) ) {
			return null;
		}

		$fields = wp_unslash( $_POST['tl_agent'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized below.
		// phpcs:enable

		if ( empty( $fields['enabled'] ) ) {
			return null;
		}

		$inactivity = isset( $fields['inactivity'] ) ? absint( $fields['inactivity'] ) : Grants::DEFAULT_INACTIVITY;

		return array(
			'operations' => isset( $fields['operations'] ) ? array_map( 'sanitize_key', (array) $fields['operations'] ) : array(),
			'inactivity' => in_array( $inactivity, Screen::INACTIVITY, true ) ? $inactivity : Grants::DEFAULT_INACTIVITY,
		);
	}

	/**
	 * The grant handle for the envelope, sealed to the vendor's encryption
	 * key: what the vendor needs to call this grant, bound to this site.
	 * Operations no longer registered are left out.
	 *
	 * @param array $row Grant row.
	 *
	 * @return string|WP_Error Base64url sealed box.
	 */
	private function seal_handle( array $row ) {
		$stored = json_decode( (string) $row['operations'], true );
		$defs   = array();

		foreach ( is_array( $stored ) ? $stored : array() as $name => $hash ) {
			$op = $this->registry->get( (string) $name );
			if ( ! $op ) {
				continue;
			}
			$defs[ $name ] = $this->operation_def( $op, (string) $hash );
		}

		if ( ! $defs ) {
			return new WP_Error( 'no_operations', __( 'This site no longer offers any of the allowed actions.', 'trustedlogin' ) );
		}

		$handle = $this->handle( $row, $defs );

		if ( strlen( Codec::canonical_json( $handle ) ) > self::max_handle_size() ) {
			return new WP_Error( 'handle_too_large', self::too_large_text() );
		}

		$sealed = $this->seal( $handle );

		return is_wp_error( $sealed ) ? $sealed : Codec::b64url_encode( $sealed );
	}

	/**
	 * What the vendor needs to call a grant.
	 *
	 * @param array $row  Grant row.
	 * @param array $defs Operation definitions.
	 *
	 * @return array
	 */
	private function handle( array $row, array $defs ): array {
		return array(
			'actor_policy'       => (string) $row['actor_policy'],
			'agent_code'         => (string) $row['agent_code'],
			'audience'           => (string) $row['audience'],
			'blog_id'            => (int) $row['blog_id'],
			'expires_at'         => (int) $row['expires_at'],
			'grant_id'           => (string) $row['id'],
			'inactivity_seconds' => (int) $row['inactivity_seconds'],
			'key_id'             => (string) $row['key_id'],
			'ns'                 => $this->ns(),
			'operations'         => (object) $defs,
			'site_url'           => Codec::normalize_audience( get_site_url() ),
			'v'                  => 1,
		);
	}

	/**
	 * How many bytes a handle can have before it is sealed. Sealing adds a
	 * fixed number, and base64url makes 4 characters of 3 bytes.
	 *
	 * @return int
	 */
	private static function max_handle_size(): int {
		$room = self::MAX_HANDLE_METADATA - strlen( (string) wp_json_encode( array( self::ENVELOPE_META_KEY => '' ) ) );

		return intdiv( $room * 3, 4 ) - SODIUM_CRYPTO_BOX_SEALBYTES;
	}

	/**
	 * How many bytes each operation takes in the handle, and how many there
	 * are for the ones the customer allows. The page adds them up before
	 * access is granted.
	 *
	 * @param string[] $names Registered operations.
	 *
	 * @return array{sizes: int[], room: int}
	 */
	public function handle_room( array $names ): array {
		$sizes = array();

		foreach ( $names as $name ) {
			$op = $this->registry->get( $name );

			// With a comma after it, and without the braces around it.
			$sizes[ $name ] = strlen( Codec::canonical_json( array( $name => $this->operation_def( $op, $op['hash'] ) ) ) ) - 1;
		}

		// Values as long as those of a real grant.
		$row = array(
			'actor_policy'       => $this->actor_policy(),
			'agent_code'         => Codec::random_code(),
			'audience'           => Codec::site_audience(),
			'blog_id'            => get_current_blog_id(),
			'expires_at'         => time(),
			'id'                 => Codec::random_id(),
			'inactivity_seconds' => Grants::MAX_INACTIVITY,
			'key_id'             => Codec::key_id( '' ),
		);

		return array(
			'sizes' => $sizes,
			// The last operation has no comma.
			'room'  => self::max_handle_size() - strlen( Codec::canonical_json( $this->handle( $row, array() ) ) ) + 1,
		);
	}

	/**
	 * Says that the allowed operations don't fit in the handle.
	 *
	 * @return string
	 */
	public static function too_large_text(): string {
		return __( 'The actions you ticked are too large to send to the support team together. Untick one or more of them.', 'trustedlogin' );
	}

	/**
	 * Revoking support access ends the agent grants that live with it before
	 * anything else happens. Revoke all also ends the other agent grants, when
	 * the user may stop agent access.
	 *
	 * @param string $identifier Support user identifier, or `all`.
	 * @param string $reason     `expiry` from the timer that ends support access.
	 *
	 * @return void
	 */
	public function on_revoke( $identifier, $reason = '' ): void {
		// Support access can have been extended after the timer was set. Revoker looks at that.
		if ( 'expiry' === $reason || ! $this->storage->installed() ) {
			return;
		}

		( new AgentAccess( $this->ns() ) )->end( (string) $identifier );

		if ( 'all' === $identifier && is_user_logged_in() && $this->current_user_can_stop() ) {
			$this->grants->end_all( self::end_reason_of( get_current_user_id() ), get_current_user_id() );
		}
	}

	/**
	 * Ends the agent grants that live with a support login that is deleted or
	 * removed from this site.
	 *
	 * @param int $user_id User being deleted.
	 *
	 * @return void
	 */
	public function on_user_deleted( $user_id ): void {
		$support_user = new SupportUser( $this->config, $this->logging );
		$user         = get_userdata( (int) $user_id );
		$id           = $user ? $support_user->get_user_identifier( $user ) : '';

		if ( ! is_string( $id ) || '' === $id ) {
			return;
		}

		( new AgentAccess( $this->ns() ) )->end( $id );

		// On a network, the support login of one site can be a member of others.
		if ( $support_user->get_expiration( $user ) ) {
			$this->report_deleted_user( $user->ID );
		}
	}

	/**
	 * Tells the TrustedLogin service that a support login is gone, when it was
	 * not deleted by a revoke. The service would go on giving the vendor the
	 * agent handle of the old grant.
	 *
	 * @param int $user_id User being deleted.
	 *
	 * @return void
	 */
	private function report_deleted_user( int $user_id ): void {
		$secret_id = ( new Revoker( $this->config, $this->logging ) )->get_revoke_id( $user_id );

		if ( is_wp_error( $secret_id ) ) {
			return;
		}

		// A revoke or an extension that deletes the user holds this lock, and tells the service itself.
		$lock = RevokeLock::acquire( $this->ns(), $secret_id );

		if ( $lock ) {
			( new Cron( $this->config, $this->logging ) )->queue_saas_revoke( $secret_id, true );
		}
	}

	/**
	 * Whether the support login a grant lives with can still be used on this
	 * site. Support access can also end while the vendor's plugin is not
	 * running, and nothing ends the grant then.
	 *
	 * @param string $support_id Support login identifier.
	 *
	 * @return bool|null Null when the database did not answer.
	 */
	private function has_support_login( string $support_id ): ?bool {
		global $wpdb;

		$support_user = new SupportUser( $this->config, $this->logging );
		$user         = $support_user->get( $support_id );

		if ( ! $user && '' !== (string) $wpdb->last_error ) {
			return null;
		}

		return $user && (int) $support_user->get_expiration( $user ) > time();
	}

	/**
	 * Ends the grants of a support login that is gone from this site or has
	 * expired.
	 *
	 * @param string $support_id Support login identifier. Empty for a grant made without support access.
	 *
	 * @return bool Whether agents may go on.
	 */
	public function check_support_login( string $support_id ): bool {
		$has_login = '' === $support_id ? true : $this->has_support_login( $support_id );

		if ( false === $has_login ) {
			$this->grants->end_with_support( $support_id );
		}

		return true === $has_login;
	}

	/**
	 * Seals a request-link grant to the vendor's encryption key and delivers
	 * it to the vendor.
	 *
	 * @param array $row  Grant row.
	 * @param array $defs Operation definitions.
	 *
	 * @return true|WP_Error
	 */
	private function deliver( array $row, array $defs ) {
		$sealed = $this->seal(
			array(
				'audience'           => $row['audience'],
				'blog_id'            => (int) $row['blog_id'],
				'expires_at'         => (int) $row['expires_at'],
				'grant_id'           => $row['id'],
				'inactivity_seconds' => (int) $row['inactivity_seconds'],
				'key_id'             => $row['key_id'],
				'ns'                 => $this->ns(),
				'operations'         => (object) $defs,
				'request_id'         => (string) $row['request_id'],
				'run_ref'            => (string) $row['run_ref'],
				'v'                  => 1,
			)
		);

		if ( is_wp_error( $sealed ) ) {
			return $sealed;
		}

		return $this->delivery()->deliver( $this->ns(), $sealed );
	}

	/**
	 * Seals a payload, as canonical JSON, to the vendor's encryption key.
	 *
	 * @param array $payload Payload.
	 *
	 * @return string|WP_Error Raw sealed box.
	 */
	private function seal( array $payload ) {
		$encryption = new Encryption( $this->config, $this->remote, $this->logging );
		$box_key    = $encryption->get_vendor_public_key();

		if ( is_wp_error( $box_key ) ) {
			return $box_key;
		}

		$box_key = hex2bin( (string) $box_key );

		if ( ! is_string( $box_key ) || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $box_key ) ) {
			return new WP_Error( 'invalid_vendor_key', __( 'The vendor encryption key is not valid.', 'trustedlogin' ) );
		}

		return sodium_crypto_box_seal( Codec::canonical_json( $payload ), $box_key );
	}

	/**
	 * Ends agent access on the current site and removes its tables and
	 * options, unless another installed plugin of the vendor uses them.
	 * {@see \TrustedLogin\Client::uninstall()} does this on every site.
	 *
	 * @return array{tables: int, options: int}
	 */
	public function uninstall(): array {
		if ( $this->storage->installed() ) {
			$this->grants->end_all( 'support access ended' );
		}

		return $this->storage->uninstall();
	}
}
