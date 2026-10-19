<?php
/**
 * Agent access module.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Config;
use TrustedLogin\Cron;
use TrustedLogin\Encryption;
use TrustedLogin\Logging;
use TrustedLogin\Remote;
use TrustedLogin\SiteAccess;
use TrustedLogin\SupportUser;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Lets the vendor's agents call registered read operations on this site,
 * within a grant the customer gives on the agent access screen.
 *
 * Loaded only on PHP 7.2+, WordPress 5.7+ with Ed25519 available. Hooks are
 * added only when the vendor config sets `agent/enabled`.
 */
final class Agent {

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
		$this->registry = new Registry( $config->ns(), new Builtins() );
		$this->ledger   = new Ledger( $this->storage );
		$this->grants   = new Grants( $this->storage, $this->ledger );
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

		add_action( 'rest_api_init', array( $this, 'rest_api_init' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_meta_cap' ), 10, 2 );
		add_action( Cron::RECONCILE_HOOK, array( $this, 'cron' ), 2 );
		add_action( 'trustedlogin/' . $this->ns() . '/access/created', array( $this, 'on_support_created' ) );
		add_action( 'trustedlogin/' . $this->ns() . '/access/extended', array( $this, 'on_support_extended' ) );
		add_action( 'delete_user', array( $this, 'on_user_deleted' ) );
		add_action( 'wpmu_delete_user', array( $this, 'on_user_deleted' ) );

		$this->screen->init();
	}

	/**
	 * Registers operations and the route.
	 *
	 * @return void
	 */
	public function rest_api_init(): void {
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
	 * Maps the grant capability, and only it.
	 *
	 * @param string[] $caps Primitive caps.
	 * @param string   $cap  Requested cap.
	 *
	 * @return string[]
	 */
	public function map_meta_cap( $caps, $cap ) {
		if ( $cap !== $this->grant_capability() ) {
			return $caps;
		}

		/**
		 * Filters the primitive capability required to grant agent access.
		 * Pausing and ending stay open to `manage_options` either way.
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
	 * Runs an operation inside the read-only guard.
	 *
	 * @param array $op    Operation.
	 * @param Grant $grant Grant.
	 * @param array $input Validated input.
	 *
	 * @return array{ok: bool, value?: mixed, json?: string, error?: string}
	 */
	public function run_operation( array $op, Grant $grant, array $input ): array {
		$guard   = new Guard();
		$encoded = null;
		$error   = '';

		$guard->start();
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
		} catch ( GuardException $e ) {
			$error = 'guard:' . $e->getMessage();
		} catch ( \Throwable $e ) {
			$error = 'exception';
		} finally {
			$guard->stop();
		}

		if ( $guard->refused_sql() ) {
			$error = 'guard:sql';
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
	 * Maintenance from cron and the grant screen: reconcile, purge, and queue
	 * end notices.
	 *
	 * @return void
	 */
	public function cron(): void {
		if ( ! $this->storage->ready() ) {
			return;
		}

		$this->storage->purge( 100 );
		$this->grants->reconcile( 50 );
		$this->queue_end_notices();
	}

	/**
	 * Queues end notices for grants not yet reported. No delivery service is
	 * available for agent end notices, so they stay queued as unsent and
	 * `end_reported` stays 0.
	 *
	 * @return array[] The queue.
	 */
	public function queue_end_notices(): array {
		$option = $this->storage->option( 'end_notices' );
		$queue  = get_option( $option, array() );
		$queue  = is_array( $queue ) ? $queue : array();

		foreach ( $this->grants->unreported( 50 ) as $row ) {
			if ( isset( $queue[ $row['id'] ] ) ) {
				continue;
			}
			$queue[ $row['id'] ] = array(
				'grant_id'   => $row['id'],
				'end_reason' => $row['end_reason'],
				'call_count' => (int) $row['call_count'],
				'ended_at'   => (int) $row['ended_at'],
				'state'      => 'unsent',
				'queued_at'  => time(),
			);
		}

		if ( count( $queue ) > 500 ) {
			$queue = array_slice( $queue, -500, null, true );
		}

		update_option( $option, $queue, false );

		return $queue;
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
		 * @param Delivery $delivery Delivery.
		 */
		$filtered = apply_filters( 'trustedlogin/' . $this->ns() . '/agent/delivery', $delivery );

		return $filtered instanceof Delivery ? $filtered : $delivery;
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
	 * The access key as the Grant Support Access page shows it.
	 *
	 * @return string Empty when it is not available.
	 */
	public function access_key(): string {
		$key = ( new SiteAccess( $this->config, $this->logging ) )->get_access_key();

		return is_string( $key ) ? $key : '';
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
			if ( ! $op ) {
				return new WP_Error( 'unknown_operation', __( 'This site no longer offers one of the requested actions.', 'trustedlogin' ) );
			}
			$map[ $name ] = $op['hash'];

			$def               = new \stdClass();
			$def->description  = (string) $op['description'];
			$def->hash         = $op['hash'];
			$def->input_schema = Codec::schema_value( $op['input_schema'] );
			$def->label        = (string) $op['label'];
			$def->sensitive    = (bool) $op['sensitive'];
			$defs[ $name ]     = $def;
		}

		if ( ! $map ) {
			return new WP_Error( 'no_operations', __( 'Choose at least one action to allow.', 'trustedlogin' ) );
		}

		return array( $map, $defs );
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
	 * Mints a grant from a verified request link. It lives with the active
	 * support login when there is one, otherwise it lasts 24 hours. A grant
	 * that cannot be delivered is ended.
	 *
	 * @param array    $link       Verified link payload.
	 * @param string[] $operations Operations the customer ticked.
	 * @param int      $inactivity Seconds.
	 *
	 * @return array|WP_Error Grant row.
	 */
	public function grant( array $link, array $operations, int $inactivity ) {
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
				'key_id'             => $link['key_id'],
				'key_pub'            => $link['key_pub'],
				'expires_at'         => $support ? $support['expires_at'] : time() + DAY_IN_SECONDS,
				'inactivity_seconds' => $inactivity,
				'created_by'         => get_current_user_id(),
			)
		);

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$delivered = $this->deliver( $row, $ops[1], array() );

		if ( is_wp_error( $delivered ) ) {
			$this->grants->end( $row['id'], 'delivery failed' );
			return $delivered;
		}

		return $row;
	}

	/**
	 * Mints the agent grant chosen on the Grant form, alongside the support
	 * login just created, and delivers it keyed by the access key's hash.
	 *
	 * @param string[] $operations Operations the customer ticked.
	 * @param int      $inactivity Seconds.
	 *
	 * @return array|WP_Error Grant row.
	 */
	public function grant_with_support( array $operations, int $inactivity ) {
		$support = $this->active_support();

		if ( ! $support ) {
			return new WP_Error( 'no_support_access', __( 'Support access is not active.', 'trustedlogin' ) );
		}

		$access_key = $this->access_key();

		if ( '' === $access_key ) {
			return new WP_Error( 'no_access_key', __( 'The site access key is not available.', 'trustedlogin' ) );
		}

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
				'actor_policy'       => 'any',
				'operations'         => $ops[0],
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

		$delivered = $this->deliver( $row, $ops[1], array( 'access_key_hash' => hash( 'sha256', $access_key ) ) );

		if ( is_wp_error( $delivered ) ) {
			$this->grants->end( $row['id'], 'delivery failed' );
			return $delivered;
		}

		return $row;
	}

	/**
	 * After support access is created from the Grant form, creates the agent
	 * grant when the customer ticked the agent option.
	 *
	 * @return void
	 */
	public function on_support_created(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce is checked here.
		if ( ! wp_doing_ajax() || empty( $_POST['tl_agent'] ) || ! is_array( $_POST['tl_agent'] ) ) {
			return;
		}

		if ( ! check_ajax_referer( 'tl_nonce-' . get_current_user_id(), '_nonce', false ) || ! current_user_can( $this->grant_capability() ) ) {
			return;
		}

		$fields = wp_unslash( $_POST['tl_agent'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitized below.
		// phpcs:enable

		if ( empty( $fields['enabled'] ) ) {
			return;
		}

		$this->storage->install();
		$this->registry->load();

		$operations = isset( $fields['operations'] ) ? array_map( 'sanitize_key', (array) $fields['operations'] ) : array();
		$inactivity = isset( $fields['inactivity'] ) ? absint( $fields['inactivity'] ) : Grants::DEFAULT_INACTIVITY;

		if ( ! in_array( $inactivity, Screen::INACTIVITY, true ) ) {
			$inactivity = Grants::DEFAULT_INACTIVITY;
		}

		$result = $this->storage->ready() ? $this->grant_with_support( $operations, $inactivity ) : new WP_Error( 'not_configured', $this->storage->unavailable_reason() );

		if ( is_wp_error( $result ) ) {
			$this->logging->log( 'Agent access was not created: ' . $result->get_error_code(), __METHOD__, 'error' );
			/* translators: %s: the reason. */
			$this->screen->flash( 'error', sprintf( __( 'Support access was granted, but AI agent access was not: %s', 'trustedlogin' ), $result->get_error_message() ) );
		}
	}

	/**
	 * Extending support access moves the agent grant to the same expiry.
	 *
	 * @return void
	 */
	public function on_support_extended(): void {
		$support = $this->active_support();

		if ( $support && $this->storage->ready() ) {
			$this->grants->follow_support( $support['id'], $support['expires_at'] );
		}
	}

	/**
	 * Deleting a support login, by revoke, Revoke all, expiry, the sweep or
	 * the Users screen, ends the agent grants that live with it.
	 *
	 * @param int $user_id User being deleted.
	 *
	 * @return void
	 */
	public function on_user_deleted( $user_id ): void {
		if ( ! $this->storage->ready() ) {
			return;
		}

		$id = ( new SupportUser( $this->config, $this->logging ) )->get_user_identifier( (int) $user_id );

		if ( is_string( $id ) && '' !== $id ) {
			$this->grants->end_with_support( $id );
		}
	}

	/**
	 * Seals the grant payload to the vendor's encryption key and delivers it.
	 *
	 * @param array $row   Grant row.
	 * @param array $defs  Operation definitions.
	 * @param array $extra Extra payload fields.
	 *
	 * @return true|WP_Error
	 */
	private function deliver( array $row, array $defs, array $extra ) {
		$payload = array_merge(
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
			),
			$extra
		);

		$encryption = new Encryption( $this->config, $this->remote, $this->logging );
		$box_key    = $encryption->get_vendor_public_key();

		if ( is_wp_error( $box_key ) ) {
			return $box_key;
		}

		$box_key = hex2bin( (string) $box_key );

		if ( ! is_string( $box_key ) || SODIUM_CRYPTO_BOX_PUBLICKEYBYTES !== strlen( $box_key ) ) {
			return new WP_Error( 'invalid_vendor_key', __( 'The vendor encryption key is not valid.', 'trustedlogin' ) );
		}

		$sealed = sodium_crypto_box_seal( Codec::canonical_json( $payload ), $box_key );

		return $this->delivery()->deliver( $this->ns(), $sealed );
	}

	/**
	 * Drops this namespace's agent tables and options. Call it from the
	 * vendor plugin's `uninstall.php`.
	 *
	 * @return array{tables: int, options: int}
	 */
	public function uninstall(): array {
		return $this->storage->uninstall();
	}
}
