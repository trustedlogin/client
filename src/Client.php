<?php
/**
 * ###                    ###
 * ###   HEY DEVELOPER!   ###
 * ###                    ###
 * ###  (read me first)   ###
 *
 * Thanks for integrating TrustedLogin.
 *
 * 0. If you haven't already, sign up for a TrustedLogin account {@see https://www.trustedlogin.com}
 * 1. Namespace the installation ({@see https://www.trustedlogin.com/configuration/} to learn how)
 * 2. Instantiate this class with a configuration object (really, go see {@see https://www.trustedlogin.com/configuration/} for more info)
 *
 * Class Client
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2023 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Exception;
use WP_Error;

/**
 * The TrustedLogin all-in-one drop-in class.
 *
 * @since 1.0.0
 */
final class Client {

	/**
	 * The current SDK version.
	 *
	 * @var string The current SDK version.
	 * @since 1.0.0
	 */
	const VERSION = '1.12.0';

	/**
	 * The oldest WordPress version on which support access can be granted, extended and used.
	 *
	 * Support access is removed on older versions too, down to WordPress 4.1.
	 *
	 * @since 1.12.0
	 *
	 * @var string
	 */
	const MINIMUM_WP_VERSION = '4.5';

	/**
	 * Instance of Config
	 *
	 * @since 1.0.0
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Whether the configuration is valid.
	 *
	 * @since 1.0.0
	 *
	 * @var bool True if the configuration is valid; false if not.
	 */
	public static $valid_config;

	/**
	 * Instance of Logging
	 *
	 * @since 1.0.0
	 *
	 * @var null|Logging $logging
	 */
	private $logging;

	/**
	 * Instance of SupportUser
	 *
	 * @since 1.0.0
	 *
	 * @var SupportUser $support_user
	 */
	private $support_user;

	/**
	 * Instance of Remote
	 *
	 * @since 1.0.0
	 *
	 * @var Remote $remote
	 */
	private $remote;

	/**
	 * Instance of Cron
	 *
	 * @since 1.0.0
	 *
	 * @var Cron $cron
	 */
	private $cron;

	/**
	 * Instance of Endpoint
	 *
	 * @since 1.0.0
	 *
	 * @var Endpoint $endpoint
	 */
	private $endpoint;

	/**
	 * Instance of Admin
	 *
	 * @since 1.0.0
	 *
	 * @var Admin $admin
	 */
	private $admin;

	/**
	 * Instance of Compatibility
	 *
	 * @since 1.12.0
	 *
	 * @var Compatibility $compatibility
	 */
	private $compatibility;

	/**
	 * Instance of Ajax
	 *
	 * @since 1.0.0
	 *
	 * @var Ajax
	 */
	private $ajax;

	/**
	 * Instance of SiteAccess
	 *
	 * @since 1.0.0
	 *
	 * @var SiteAccess $site_access
	 */
	private $site_access;

	/**
	 * Agent access module, once {@see Client::agent()} has loaded it.
	 *
	 * @var \TrustedLogin\Agent\Agent|null $agent
	 */
	private $agent;


	/**
	 * TrustedLogin constructor.
	 *
	 * With initialization enabled and a nonempty namespace, cleanup hooks run even if startup throws.
	 *
	 * @since 1.0.0
	 *
	 * @see https://docs.trustedlogin.com/ for more information.
	 *
	 * @param Config $config The configuration object.
	 * @param bool   $init Whether to initialize everything on instantiation.
	 *
	 * @throws Exception If initializing is prevented via constants or the configuration isn't valid, throws exception.
	 *
	 * @returns void If no errors, returns void. Otherwise, throws exceptions.
	 */
	public function __construct( Config $config, $init = true ) {

		$this->config = $config;

		$this->logging = new Logging( $config );

		$this->cron = new Cron( $this->config, $this->logging );

		if ( $init && '' !== $config->ns() ) {
			$this->cron->init();
		}

		$should_initialize = self::should_init( $config );

		if ( is_wp_error( $should_initialize ) ) {
			throw new Exception( esc_html( $should_initialize->get_error_message() ), 403 );
		}

		try {
			self::$valid_config = $config->validate();
		} catch ( Exception $exception ) {
			self::$valid_config = false;
			throw $exception;
		}

		$this->support_user = new SupportUser( $this->config, $this->logging );

		$this->site_access = new SiteAccess( $this->config, $this->logging );

		// Remote / LoginAttempts must be built BEFORE Endpoint —
		// Endpoint::fail_login delegates to LoginAttempts on the
		// login_failed branch, and LoginAttempts wraps Remote.
		$this->remote = new Remote( $this->config, $this->logging );

		$login_attempts = new LoginAttempts( $this->config, $this->remote, $this->logging );

		$this->endpoint = new Endpoint( $this->config, $this->logging, $login_attempts, $this->support_user );

		$form = new Form( $this->config, $this->logging, $this->support_user, $this->site_access );

		$this->admin = new Admin( $this->config, $form, $this->support_user );

		$this->compatibility = new Compatibility( $form );

		$this->ajax = new Ajax( $this->config, $this->logging, $this );

		// Without the vendor's setting, no agent code is loaded.
		if ( true === $this->config->get_setting( 'agent/enabled', false ) ) {
			$this->agent();
		}

		if ( $init ) {
			$this->init();
		}
	}

	/**
	 * Should the Client fully initialize?
	 *
	 * @since 1.0.0
	 *
	 * @param Config $config The configuration object.
	 *
	 * @return true|WP_Error
	 */
	private static function should_init( Config $config ) {

		// Disables all TL clients for the site.
		if ( defined( 'TRUSTEDLOGIN_DISABLE' ) && TRUSTEDLOGIN_DISABLE ) {
			return new WP_Error( 'disabled_globally', 'TrustedLogin has been disabled globally for this site using the TRUSTEDLOGIN_DISABLE constant.' );
		}

		$ns = $config->ns();

		// Namespace isn't set; allow Config.
		if ( empty( $ns ) ) {
			return true;
		}

		// Disables namespaced client if `TRUSTEDLOGIN_DISABLE_{NS}` is defined and truthy.
		if ( defined( 'TRUSTEDLOGIN_DISABLE_' . strtoupper( $ns ) ) && constant( 'TRUSTEDLOGIN_DISABLE_' . strtoupper( $ns ) ) ) {
			return new WP_Error( 'disabled_for_namespace', 'TrustedLogin has been disabled for this namespace using the TRUSTEDLOGIN_DISABLE_' . $ns . ' constant.' );
		}

		$meets_requirements = Encryption::meets_requirements();

		if ( ! $meets_requirements ) {
			return new WP_Error( 'does_not_meet_requirements', 'TrustedLogin could not load: the site does not meet encryption requirements.' );
		}

		return true;
	}

	/**
	 * Initialize all the things!
	 *
	 * @since 1.0.0
	 */
	public function init() {
		$this->admin->init();
		$this->compatibility->init();
		$this->endpoint->init();
		$this->remote->init();
		$this->cron->init();
		$this->ajax->init();

		if ( $this->agent ) {
			$this->agent->init();
			add_action( 'wp_ajax_tl_' . $this->config->ns() . '_allow_agent', array( $this->ajax, 'ajax_allow_agent' ) );
		}
	}

	/**
	 * Whether this site can run agent access: PHP 7.2+, WordPress 5.7+ and Ed25519.
	 *
	 * @since 1.13.0
	 *
	 * @return bool
	 */
	public static function agent_supported() {
		global $wp_version;

		return defined( 'PHP_VERSION_ID' ) && PHP_VERSION_ID >= 70200
			&& function_exists( 'sodium_crypto_sign_verify_detached' )
			&& isset( $wp_version ) && version_compare( $wp_version, '5.7', '>=' );
	}

	/**
	 * The agent access module, also when the vendor has it turned off.
	 * {@see Client::uninstall()} removes what it stored.
	 *
	 * Its files need PHP 7.2 and WordPress 5.7, and load at the first call.
	 *
	 * @since 1.13.0
	 *
	 * @return \TrustedLogin\Agent\Agent|null Null when the site cannot run agent access.
	 */
	public function agent() {
		if ( ! $this->agent && self::agent_supported() ) {
			$this->agent = new Agent\Agent( $this->config, $this->logging, $this->remote );
		}

		return $this->agent;
	}

	/**
	 * Deletes everything the SDK stored for one namespace. Call it from the
	 * vendor plugin's `uninstall.php`, not on deactivation: a reactivated
	 * plugin sends no webhooks until its next grant re-caches the URL.
	 *
	 * Needs no Client, so it runs when TrustedLogin is disabled by constant
	 * or the site lacks sodium.
	 *
	 * Ends agent access and drops the agent tables with the call log. They stay on
	 * a site while another installed plugin with the same namespace uses them.
	 *
	 * @since 1.11.0
	 *
	 * @param Config|string $config_or_namespace The Config the plugin boots with, or its `vendor/namespace` value.
	 *                                           Pass the Config when it sets `clone_role`, `role`,
	 *                                           `logging/directory` or `auth/api_key`. `uninstall.php` loads
	 *                                           without the plugin's main file, so role and option-name
	 *                                           filters must be added there again.
	 * @param array         $args {
	 *     Optional run options.
	 *
	 *     @type bool|null $network     Multisite: null (default) cleans every site unless wp_is_large_network(),
	 *                                  true cleans every site, false cleans the current site only.
	 *     @type bool      $delete_logs Whether to delete this namespace's log files. Default true.
	 * }
	 *
	 * @return array{agent_tables: int, support_users: int, role: bool, endpoint: bool, options: string[], cron_events: int, log_files: int, sites: int, network_skipped: bool, saas_revokes: int, saas_revokes_failed: string[]}
	 *               What was deleted. See {@see Uninstaller::run()}.
	 *
	 * @throws Exception When the namespace is empty.
	 */
	public static function uninstall( $config_or_namespace, array $args = array() ) {
		return Uninstaller::from( $config_or_namespace, $args )->run();
	}

	/**
	 * Returns the current access key (hashed license key or generated access key
	 *
	 * @since 1.0.0
	 *
	 * @see SiteAccess::get_access_key()
	 *
	 * @return string|null|WP_Error
	 */
	public function get_access_key() {

		if ( ! self::$valid_config ) {
			return new WP_Error( 'invalid_configuration', 'TrustedLogin has not been properly configured or instantiated.', array( 'error_code' => 424 ) );
		}

		return $this->site_access->get_access_key();
	}

	/**
	 * Returns whether support access can be granted, extended and used on this site.
	 *
	 * False for invalid configuration, a disabled integration, missing encryption requirements
	 * or an unsupported WordPress version. Use it to hide links to the Grant Access screen.
	 *
	 * @since 1.13.0
	 *
	 * @param Config $config The configuration object.
	 *
	 * @return bool
	 */
	public static function is_available( Config $config ) {
		$available = true === self::should_init( $config ) && self::is_wp_supported();
		if ( ! $available ) {
			return false;
		}

		try {
			return $config->validate();
		} catch ( Exception $exception ) {
			return false;
		}
	}

	/**
	 * Returns whether support access can be granted, extended and used on this site's WordPress version.
	 *
	 * On versions it returns false for, the Grant Access screen asks the customer to update WordPress.
	 * {@see Client::is_available()} also checks whether TrustedLogin is turned off.
	 *
	 * @since 1.12.0
	 *
	 * @return bool
	 */
	public static function is_wp_supported() {
		return version_compare( Utils::get_wp_version(), self::MINIMUM_WP_VERSION, '>=' );
	}

	/**
	 * Creates a TrustedLogin support user.
	 *
	 * @since 1.0.0
	 * @since 1.5.0 Added $ticket_data parameter.
	 *
	 * @param bool       $include_debug_data Whether to include debug data in the response.
	 * @param array|null $ticket_data If provided, customer-provided data associated with the access request.
	 *
	 * @return array|WP_Error
	 */
	public function grant_access( $include_debug_data = false, $ticket_data = null ) {

		if ( ! self::$valid_config ) {
			return new WP_Error( 'invalid_configuration', 'TrustedLogin has not been properly configured or instantiated.', array( 'error_code' => 424 ) );
		}

		if ( ! current_user_can( 'create_users' ) ) {
			return new WP_Error( 'no_cap_create_users', 'Permissions issue: You do not have the ability to create users.', array( 'error_code' => 403 ) );
		}

		if ( ! self::is_wp_supported() ) {
			return new WP_Error( 'unsupported_wordpress', Form::get_unsupported_wp_message( $this->config ), array( 'error_code' => 501 ) );
		}

		$user_id = $this->support_user->exists();

		// If the user exists already, extend access.
		if ( $user_id ) {
			return $this->extend_access( $user_id );
		}

		// Check SSL before creating a support user. Creating locally and
		// then failing the SaaS sync on the SSL gate would orphan the
		// user — it can never be used to log in because no envelope
		// reached the vendor dashboard. Fail-fast keeps state clean.
		if ( ! $this->config->meets_ssl_requirement() ) {
			return new WP_Error( 'fails_ssl_requirement', esc_html__( 'Support access requires a secure (HTTPS) connection. Please enable HTTPS on this site and try again.', 'trustedlogin' ), array( 'error_code' => 426 ) );
		}

		timer_start();

		try {
			$support_user_id = $this->support_user->create();
		} catch ( Exception $exception ) {
			$this->logging->log( 'An exception occurred trying to create a support user.', __METHOD__, 'critical', $exception );

			return new WP_Error( 'support_user_exception', $exception->getMessage(), array( 'error_code' => 500 ) );
		}

		if ( is_wp_error( $support_user_id ) ) {
			$this->logging->log( sprintf( 'Support user not created: %s (%s)', $support_user_id->get_error_message(), $support_user_id->get_error_code() ), __METHOD__, 'error' );

			$support_user_id->add_data( array( 'error_code' => 409 ) );

			return $support_user_id;
		}

		$site_identifier_hash = Encryption::get_random_hash( $this->logging );

		if ( is_wp_error( $site_identifier_hash ) ) {
			$this->delete_unsynced_support_user( $support_user_id );

			$this->logging->log( 'Could not generate a secure secret.', __METHOD__, 'error' );

			return new WP_Error( 'secure_secret_failed', 'Could not generate a secure secret.', array( 'error_code' => 501 ) );
		}

		$endpoint_hash = $this->endpoint->get_hash( $site_identifier_hash );

		$updated = $this->endpoint->update( $endpoint_hash );

		if ( ! $updated ) {
			$this->logging->log( 'Endpoint hash did not save or didn\'t update.', __METHOD__, 'info' );
		}

		$expiration_timestamp = $this->config->get_expiration_timestamp( null, true );

		// Add user meta, configure decay.
		$did_setup = $this->support_user->setup( $support_user_id, $site_identifier_hash, $expiration_timestamp, $this->cron );

		if ( is_wp_error( $did_setup ) ) {
			$this->delete_unsynced_support_user( $support_user_id );

			$did_setup->add_data( array( 'error_code' => 503 ) );

			return $did_setup;
		}

		if ( empty( $did_setup ) ) {
			$this->delete_unsynced_support_user( $support_user_id );

			return new WP_Error( 'support_user_setup_failed', 'Error updating user with identifier.', array( 'error_code' => 503 ) );
		}

		$secret_id = $this->endpoint->generate_secret_id( $site_identifier_hash, $endpoint_hash );

		if ( is_wp_error( $secret_id ) ) {
			$this->delete_unsynced_support_user( $support_user_id );

			$secret_id->add_data( array( 'error_code' => 500 ) );

			return $secret_id;
		}

		$reference_id = self::get_reference_id();

		$timing_local = timer_stop( 0, 5 );

		$return_data = array(
			'type'         => 'new',
			'key'          => $this->site_access->get_access_key(),
			'site_url'     => get_site_url(),
			'endpoint'     => $endpoint_hash,
			'identifier'   => $site_identifier_hash,
			'user_id'      => $support_user_id,
			'expiry'       => $expiration_timestamp,
			'reference_id' => $reference_id,
			'timing'       => array(
				'local'  => $timing_local,
				'remote' => null, // Updated later.
			),
		);

		timer_start();

		try {
			add_filter(
				'trustedlogin/' . $this->config->ns() . '/envelope/meta',
				array(
					$this,
					'add_meta_to_envelope',
				)
			);

			$sync    = new SiteAccess( $this->config, $this->logging, $expiration_timestamp );
			$created = $sync->sync_secret( $secret_id, $site_identifier_hash, 'create' );

			remove_filter(
				'trustedlogin/' . $this->config->ns() . '/envelope/meta',
				array(
					$this,
					'add_meta_to_envelope',
				)
			);
		} catch ( Exception $e ) {
			$exception_error = new WP_Error( $e->getCode(), $e->getMessage(), array( 'status_code' => 500 ) );

			$this->logging->log( 'There was an error creating a secret.', __METHOD__, 'error', $e );

			$this->delete_unsynced_support_user( $support_user_id );

			return $exception_error;
		}

		if ( is_wp_error( $created ) ) {

			// get_all_error_data() is only available in WP 5.6+. Fallback to get_error_data().
			$error_data = is_callable( array( $created, 'get_all_error_data' ) ) ? $created->get_all_error_data() : $created->get_error_data();

			$this->logging->log( sprintf( 'There was an issue creating access (%s): %s', $created->get_error_code(), $created->get_error_message() ), __METHOD__, 'error', $error_data );

			$created->add_data( array( 'status_code' => 503 ) );

			$this->delete_unsynced_support_user( $support_user_id );

			return $created;
		}

		$this->remember_revoke_id( $support_user_id, $secret_id );
		$return_data['timing']['remote'] = timer_stop( 0, 5 );

		timer_start();

		$action_data = array(
			'url'        => get_site_url(),
			'ns'         => $this->config->ns(),
			'action'     => 'created',
			'ref'        => $reference_id,
			'access_key' => $this->site_access->get_access_key(),
		);

		if ( $include_debug_data ) {
			$action_data['debug_data'] = $this->get_debug_data();
		}

		if ( $ticket_data ) {
			$action_data['ticket'] = $ticket_data;
		}

		/**
		 * Action performed when access is created.
		 *
		 * @since 1.0.0
		 *
		 * @param array $action_data{url:string,ns:string,action:string,ref:string,access_key:string} Array of data about the action.
		 *
		 * @usedby Remote::maybe_send_webhook()
		 */
		do_action( 'trustedlogin/' . $this->config->ns() . '/access/created', $action_data );

		$return_data['timing']['access_created_action'] = timer_stop( 0, 5 );

		return $return_data;
	}

	/**
	 * Sends support access to TrustedLogin again with the agent access the customer allows in this request.
	 *
	 * It never creates support access, and when support access ends doesn't change.
	 *
	 * @since 1.13.0
	 *
	 * @used-by Ajax::ajax_allow_agent() Checks who sent the request.
	 * @internal
	 *
	 * @return array|WP_Error
	 */
	public function allow_agent() {
		$user_id    = $this->support_user->exists();
		$user       = $user_id ? get_userdata( $user_id ) : false;
		$expiration = $user ? (int) $this->support_user->get_expiration( $user ) : 0;

		if ( $expiration <= time() ) {
			return new WP_Error( 'no_support_access', __( 'Support access has ended. Reload the page to grant it again.', 'trustedlogin' ), array( 'status_code' => 409 ) );
		}

		return $this->extend_access( $user_id, $expiration );
	}

	/**
	 * Extends the access duration for an existing Support User
	 *
	 * @since 1.0.0
	 * @since 1.13.0 Added $kept_expiration parameter.
	 *
	 * @param int $user_id         The existing Support User ID.
	 * @param int $kept_expiration When support access ends, to send it again without extending it.
	 *
	 * @return array|WP_Error
	 */
	private function extend_access( $user_id, $kept_expiration = 0 ) {

		// Check SSL BEFORE any local mutation. If we extend the user's
		// expiration first and only then notice we can't reach the SaaS,
		// local + remote state diverge: the site believes the agent's
		// access is extended, but the envelope the agent needs to log
		// in via the vendor dashboard still reflects the old expiration.
		// Fail fast so the customer is asked to enable HTTPS and retry.
		if ( ! $this->config->meets_ssl_requirement() ) {
			return new WP_Error( 'fails_ssl_requirement', esc_html__( 'Support access requires a secure (HTTPS) connection. Please enable HTTPS on this site and try again.', 'trustedlogin' ), array( 'error_code' => 426 ) );
		}

		timer_start();

		$expiration_timestamp = $kept_expiration ? $kept_expiration : $this->config->get_expiration_timestamp( null, true );

		$site_identifier_hash = $this->support_user->get_site_hash( $user_id );

		if ( is_wp_error( $site_identifier_hash ) ) {
			$this->logging->log( sprintf( 'Could not get identifier hash for existing support user account. %s (%s)', $site_identifier_hash->get_error_message(), $site_identifier_hash->get_error_code() ), __METHOD__, 'critical' );

			return $site_identifier_hash;
		}

		$secret_id = $this->endpoint->generate_secret_id( $site_identifier_hash );
		if ( is_wp_error( $secret_id ) ) {
			$secret_id->add_data( array( 'error_code' => 500 ) );
			return $secret_id;
		}

		// An extension reuses the grant ID. Cancel pending delivery before changing either deadline.
		$queue = new RevokeQueue( $this->config->ns() );
		$lock  = RevokeLock::acquire( $this->config->ns(), $secret_id );
		// A revoke can finish between the initial lookup and acquisition.
		wp_cache_delete( $user_id, 'user_meta' );
		$still_current = $lock && $site_identifier_hash === $this->support_user->get_site_hash( $user_id );
		$previous      = null;
		if ( ! $still_current || ! $queue->cancel( $secret_id, false, $previous ) ) {
			return new WP_Error( 'revoke_cancellation_failed', __( 'The pending revoke could not be cancelled. Please try again.', 'trustedlogin' ) );
		}

		$return_data = $this->sync_extension( $user_id, $site_identifier_hash, $secret_id, $expiration_timestamp, (bool) $kept_expiration );
		if ( is_wp_error( $return_data ) ) {
			// TrustedLogin still holds the grant of a support user who was removed.
			$removed    = ! SupportUserQuery::is_on_site( $user_id );
			$revoke_due = $removed || null !== $previous;
			$attempt    = null === $previous ? 1 : $previous;
			$saved      = $revoke_due && $this->cron->queue_saas_revoke_retry( $secret_id, $attempt );

			unset( $lock );

			if ( $removed ) {
				$this->announce_removal( $user_id, $saved );
			}

			return $return_data;
		}

		$this->remember_revoke_id( $user_id, $secret_id );
		$cancelled = $queue->cancel( $secret_id, true );
		if ( ! $cancelled ) {
			return new WP_Error( 'revoke_cancellation_failed', __( 'The pending revoke could not be cancelled. Please try again.', 'trustedlogin' ) );
		}

		unset( $lock );

		if ( $kept_expiration ) {
			return $return_data;
		}

		/**
		 * Action performed when access is extended.
		 *
		 * @since 1.0.0
		 *
		 * @used-by Remote::maybe_send_webhook()
		 */
		do_action(
			'trustedlogin/' . $this->config->ns() . '/access/extended',
			array(
				'url'        => get_site_url(),
				'ns'         => $this->config->ns(),
				'action'     => 'extended',
				'ref'        => self::get_reference_id(),
				'access_key' => $this->site_access->get_access_key(),
			)
		);

		return $return_data;
	}

	/**
	 * Apply the extension to the site and TrustedLogin.
	 *
	 * @param int    $user_id              Support user.
	 * @param string $site_identifier_hash Local site hash.
	 * @param string $secret_id            Grant ID.
	 * @param int    $expiration_timestamp New UTC deadline.
	 * @param bool   $is_kept              Whether that is the deadline support access has now.
	 * @return array|WP_Error
	 */
	private function sync_extension( $user_id, $site_identifier_hash, $secret_id, $expiration_timestamp, $is_kept = false ) {
		$extended = $is_kept ? true : $this->support_user->extend( $user_id, $site_identifier_hash, $expiration_timestamp, $this->cron );

		if ( is_wp_error( $extended ) ) {
			return $extended;
		}

		$timing_local = timer_stop( 0, 5 );

		$return_data = array(
			'type'       => 'extend',
			'site_url'   => get_site_url(),
			'identifier' => $site_identifier_hash,
			'user_id'    => $user_id,
			'expiry'     => $expiration_timestamp,
			'timing'     => array(
				'local'  => $timing_local,
				'remote' => null, // Updated later.
			),
		);

		timer_start();

		try {
			add_filter(
				'trustedlogin/' . $this->config->ns() . '/envelope/meta',
				array(
					$this,
					'add_meta_to_envelope',
				)
			);

			$sync    = new SiteAccess( $this->config, $this->logging, $expiration_timestamp );
			$updated = $sync->sync_secret( $secret_id, $site_identifier_hash, 'extend' );
			if ( is_wp_error( $updated ) ) {
				$updated->add_data( array( 'status_code' => 503 ) );
			}
		} catch ( Exception $e ) {
			$updated = new WP_Error( $e->getCode(), $e->getMessage(), array( 'status_code' => 500 ) );

			$this->logging->log( 'There was an error updating TrustedLogin servers.', __METHOD__, 'error', $e );
		}

		remove_filter(
			'trustedlogin/' . $this->config->ns() . '/envelope/meta',
			array(
				$this,
				'add_meta_to_envelope',
			)
		);
		if ( is_wp_error( $updated ) ) {
			$this->logging->log( sprintf( 'There was an issue extending access (%s): %s', $updated->get_error_code(), $updated->get_error_message() ), __METHOD__, 'error' );

			$this->end_undelivered_agent_access();

			// TrustedLogin still has support access as it was.
			if ( $is_kept ) {
				return $updated;
			}

			// Remove the user the way a revoke does: content goes to an administrator and the timers are cleared.
			$this->support_user->delete( $this->support_user->get_user_identifier( $user_id ), true, true );

			$missed = SupportUserQuery::is_on_site( $user_id );
			if ( $missed ) {
				$this->logging->log( 'The support user was not found by identifier and is removed by ID.', __METHOD__, 'error' );

				wp_delete_user( $user_id );

				$multisite = is_multisite();
				if ( $multisite ) {
					$this->support_user->maybe_delete_from_network( $user_id );
				}
			}

			return $updated;
		}

		$return_data['timing']['remote'] = timer_stop( 0, 5 );
		return $return_data;
	}

	/**
	 * Ends the agent access that this request added, because TrustedLogin did not take it.
	 *
	 * @since 1.13.0
	 */
	private function end_undelivered_agent_access() {
		$agent = AgentAccess::get_owner( $this->config->ns() );

		if ( $agent ) {
			$agent->on_envelope_refused();
		}
	}

	/**
	 * Tells integrations that a support user was removed because an extension could not be saved at TrustedLogin.
	 *
	 * @since 1.13.0
	 *
	 * @param int  $user_id      Support user who was removed.
	 * @param bool $revoke_saved Whether a revoke for TrustedLogin is waiting to be sent.
	 */
	private function announce_removal( $user_id, $revoke_saved ) {
		$ns = $this->config->ns();

		if ( ! $revoke_saved ) {
			$this->logging->log( 'Could not save the revoke notification.', __METHOD__, 'error' );

			/** This action is documented in src/Revoker.php */
			do_action( 'trustedlogin/' . $ns . '/revoke_notification_failed', $user_id );
		}

		/** This action is documented in src/Revoker.php */
		do_action(
			'trustedlogin/' . $ns . '/access/revoked',
			array(
				'url'    => get_site_url(),
				'ns'     => $ns,
				'action' => 'revoked',
			)
		);
	}

	/**
	 * Revoke access to a site
	 *
	 * @since 1.0.0
	 *
	 * @param string $identifier Unique ID or "all".
	 *
	 * @return bool|WP_Error See {@see Revoker::revoke()}.
	 */
	public function revoke_access( $identifier = '' ) {

		$revoker = new Revoker( $this->config, $this->logging );

		return $revoker->revoke( $identifier );
	}

	/**
	 * Retry an outstanding SaaS revoke for a single secret_id.
	 *
	 * @since 1.10.0
	 *
	 * @param string $secret_id Site secret identifier.
	 *
	 * @return bool True on success, false if the SaaS sync still failed.
	 */
	public function retry_saas_revoke( $secret_id ) {

		if ( ! is_string( $secret_id ) || '' === $secret_id ) {
			return false;
		}

		// Older Cron classes call this method to decide whether to discard a pending notice.
		$can_send = $this->config->meets_ssl_requirement();
		if ( ! $can_send ) {
			return false;
		}

		$lock = RevokeLock::acquire( $this->config->ns(), $secret_id );
		if ( ! $lock ) {
			return false;
		}

		$from_cron = current_filter() === 'trustedlogin/' . $this->config->ns() . '/site/retry_revoke';
		if ( $from_cron ) {
			$queue   = new RevokeQueue( $this->config->ns() );
			$pending = $queue->read( true );
			if ( ! isset( $pending[ $secret_id ] ) ) {
				return true;
			}
		}

		$revoker = new Revoker( $this->config, $this->logging );
		return ! is_wp_error( $revoker->send_saas_revoke( $secret_id ) );
	}

	/**
	 * Adds PLAINTEXT metadata to the envelope, including reference ID.
	 *
	 * @since 1.0.0
	 *
	 * @param array $metadata Array of metadata that will be sent UNENCRYPTED, PLAIN TEXT with the Envelope.
	 *
	 * @return array Array of metadata that will be sent with the Envelope.
	 */
	public function add_meta_to_envelope( $metadata = array() ) {

		$reference_id = self::get_reference_id();

		if ( $reference_id ) {
			$metadata['reference_id'] = $reference_id;
		}

		return $metadata;
	}

	/**
	 * Rolls back a support user whose grant failed partway. On multisite
	 * the user is removed from the current site, and deleted from the
	 * network only when they belong to no other site. A user who had an
	 * account before the grant keeps it.
	 *
	 * @since 1.10.0
	 *
	 * @param int $support_user_id The user id to remove.
	 *
	 * @return void
	 */
	private function delete_unsynced_support_user( $support_user_id ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		// wpmu_delete_user lives in wp-admin/includes/ms.php which isn\'t
		// auto-loaded outside network admin context. Without this load
		// the network user row leaks every time rollback fires from
		// admin_init / template_redirect.
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}

		$this->end_undelivered_agent_access();

		if ( $this->support_user->undo_add_back( $support_user_id ) ) {
			return;
		}

		$deleted = wp_delete_user( $support_user_id );

		if ( $deleted && is_multisite() ) {
			$this->support_user->maybe_delete_from_network( $support_user_id );
		}
	}

	/**
	 * Keep the confirmed ID for cleanup if sodium later becomes unavailable.
	 *
	 * @since 1.13.0
	 *
	 * @param int    $user_id   Support user on this site.
	 * @param string $secret_id Grant ID accepted by TrustedLogin.
	 */
	private function remember_revoke_id( $user_id, $secret_id ) {
		update_user_option(
			$user_id,
			'tl_' . $this->config->ns() . '_revoke_id',
			array(
				'site' => get_site_url(),
				'id'   => $secret_id,
			)
		);
	}

	/**
	 * Gets the reference ID passed to the request via POST or GET using `reference_id` or `ref` keys.
	 *
	 * @since 1.0.0
	 *
	 * @return string|null Sanitized reference ID (escaped with esc_html) if exists. NULL if not.
	 */
	public static function get_reference_id() {

		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		$reference_id = Utils::get_request_param( 'reference_id' );

		if ( $reference_id ) {
			return esc_html( $reference_id );
		}

		$ref = Utils::get_request_param( 'ref' );

		if ( $ref ) {
			return esc_html( $ref );
		}

		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash

		return null;
	}

	/**
	 * Returns the debug data for the current website.
	 *
	 * @since 1.4.0
	 *
	 * @return string|false|null String: A text-formatted summary of WP Debug Data; false: the debug data setting wasn't enabled; null: there was an error.
	 */
	private function get_debug_data() {

		if ( ! $this->config->get_setting( 'webhook/debug_data' ) ) {
			return false;
		}

		if ( ! class_exists( 'WP_Debug_Data' ) ) {
			include_once ABSPATH . 'wp-admin/includes/class-wp-debug-data.php';
		}

		if ( ! class_exists( 'WP_Debug_Data' ) ) {
			$this->logging->log( 'WP_Debug_Data failed to be loaded.', __METHOD__, 'error' );

			return null;
		}

		try {
			$info = \WP_Debug_Data::debug_data();
		} catch ( \ImagickException $exception ) {
			unset( $exception ); // Imagick failure inside WP_Debug_Data — surface as null, no detail needed.
			return null;
		}

		$debug_data = \WP_Debug_Data::format( $info, 'info' );

		// Remove backtick added by WP.
		$debug_data = trim( $debug_data, '`' );

		// Format Markdown in Zapier-friendly manner (`### Heading`, not `### Heading ###`).
		$debug_data = str_replace( "###\n", "\n", $debug_data );

		// Add two spaces to create line breaks in Markdown.
		$debug_data = str_replace( "\n", "  \n", $debug_data );

		return $debug_data;
	}
}
