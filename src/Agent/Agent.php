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
	 * Admin screen.
	 *
	 * @var AdminPage
	 */
	private $admin;

	/**
	 * Whether this request already ran request-time maintenance.
	 *
	 * @var bool
	 */
	private $maintained = false;

	/**
	 * Whether the runtime meets the module's requirements.
	 *
	 * @return bool
	 */
	public static function supported(): bool {
		global $wp_version;

		return PHP_VERSION_ID >= 70200
			&& function_exists( 'sodium_crypto_sign_verify_detached' )
			&& isset( $wp_version ) && version_compare( $wp_version, '5.7', '>=' );
	}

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
		$this->admin    = new AdminPage( $this );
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

		$this->admin->init();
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

		$this->grants->reconcile( 50 );
		$this->storage->purge( 100 );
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

		$this->grants->reconcile( 50 );
		$this->storage->purge( 100 );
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
	 * Mints a grant from a verified link and the customer's choices, then
	 * delivers it. A grant that cannot be delivered is ended.
	 *
	 * @param array    $link       Verified link payload.
	 * @param string[] $operations Operations the customer ticked.
	 * @param int      $duration   Seconds.
	 * @param int      $inactivity Seconds.
	 *
	 * @return array|WP_Error Grant row.
	 */
	public function grant( array $link, array $operations, int $duration, int $inactivity ) {
		$operations = array_values( array_intersect( $link['operations'], $operations ) );

		if ( ! $operations ) {
			return new WP_Error( 'no_operations', __( 'Choose at least one action to allow.', 'trustedlogin' ) );
		}

		$map  = array();
		$defs = array();
		foreach ( $operations as $name ) {
			$op = $this->registry->get( $name );
			if ( ! $op ) {
				return new WP_Error( 'unknown_operation', __( 'This site no longer offers one of the requested actions.', 'trustedlogin' ) );
			}
			$map[ $name ] = $op['hash'];

			$def                = new \stdClass();
			$def->description   = (string) $op['description'];
			$def->hash          = $op['hash'];
			$def->input_schema  = Codec::schema_value( $op['input_schema'] );
			$def->label         = (string) $op['label'];
			$def->sensitive     = (bool) $op['sensitive'];
			$defs[ $name ]      = $def;
		}

		$row = $this->grants->mint(
			array(
				'request_id'         => $link['request_id'],
				'run_ref'            => $link['run_ref'],
				'reference'          => $link['reference'],
				'actor_policy'       => $link['actor_type'],
				'operations'         => $map,
				'key_id'             => $link['key_id'],
				'key_pub'            => $link['key_pub'],
				'duration_seconds'   => $duration,
				'inactivity_seconds' => $inactivity,
				'created_by'         => get_current_user_id(),
			)
		);

		if ( is_wp_error( $row ) ) {
			return $row;
		}

		$delivered = $this->deliver( $row, $defs );

		if ( is_wp_error( $delivered ) ) {
			$this->grants->end( $row['id'], 'delivery failed' );
			return $delivered;
		}

		return $row;
	}

	/**
	 * Seals the grant payload to the vendor's encryption key and delivers it.
	 *
	 * @param array $row  Grant row.
	 * @param array $defs Operation definitions.
	 *
	 * @return true|WP_Error
	 */
	private function deliver( array $row, array $defs ) {
		$payload = array(
			'audience'           => $row['audience'],
			'blog_id'            => (int) $row['blog_id'],
			'expires_at'         => (int) $row['expires_at'],
			'grant_id'           => $row['id'],
			'inactivity_seconds' => (int) $row['inactivity_seconds'],
			'key_id'             => $row['key_id'],
			'ns'                 => $this->ns(),
			'operations'         => (object) $defs,
			'request_id'         => $row['request_id'],
			'run_ref'            => $row['run_ref'],
			'v'                  => 1,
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
