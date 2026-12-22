<?php
/**
 * Class SupportUser
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2021 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;
use WP_User;

/**
 * The TrustedLogin all-in-one drop-in class.
 *
 * @since 1.0.0
 *
 * @property SupportRole $role The SupportRole object for the user. Called just-in-time via __get().
 */
final class SupportUser {

	/**
	 * The query parameter used to pass the unique user ID.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	const ID_QUERY_PARAM = 'tlid';

	/**
	 * Seconds after registration during which the expired-access sweep leaves
	 * a support user alone.
	 *
	 * @since 1.11.0
	 *
	 * @var int
	 */
	const RECONCILE_GRACE_PERIOD = 300;

	/**
	 * Config instance.
	 *
	 * @since 1.0.0
	 *
	 * @var Config $config
	 */
	private $config;

	/**
	 * Logging instance.
	 *
	 * @since 1.0.0
	 *
	 * @var Logging $logging
	 */
	private $logging;

	/**
	 * The SupportRole object for the user. Called just-in-time via __get().
	 *
	 * @since 1.0.0
	 *
	 * @var SupportRole $role
	 */
	protected $role;

	/**
	 * Created on the first support user lookup.
	 *
	 * @since 1.13.0
	 *
	 * @var SupportUserQuery|null $query
	 */
	private $query;

	/**
	 * The namespaced setting name for storing the unique identifier hash in user meta.
	 *
	 * @var string $user_identifier_meta_key
	 * @since 1.0.0
	 * @example tl_{vendor/namespace}_id
	 */
	private $user_identifier_meta_key;

	/**
	 * The namespaced setting name for storing the site identifier hash in user meta.
	 *
	 * @var string $site_hash_meta_key
	 * @since 1.0.0
	 * @example tl_{vendor/namespace}_site_hash
	 */
	private $site_hash_meta_key;

	/**
	 * The namespaced setting name for storing the timestamp the user expires.
	 *
	 * @var string $expires_meta_key
	 * @since 1.0.0
	 * @example tl_{vendor/namespace}_expires
	 */
	private $expires_meta_key;

	/**
	 * The ID of the user who created the TrustedLogin access.
	 *
	 * @var string $created_by_meta_key
	 * @since 1.0.0
	 */
	private $created_by_meta_key;

	/**
	 * The account that {@see create()} added back to this site, or 0.
	 *
	 * @since 1.13.0
	 *
	 * @var int $added_back_user_id
	 */
	private $added_back_user_id = 0;

	/**
	 * SupportUser constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Config  $config Config instance.
	 * @param Logging $logging Logging instance.
	 */
	public function __construct( Config $config, Logging $logging ) {
		$this->config  = $config;
		$this->logging = $logging;
		$this->role    = new SupportRole( $config, $logging );

		$this->user_identifier_meta_key = 'tl_' . $config->ns() . '_id';
		$this->site_hash_meta_key       = 'tl_' . $config->ns() . '_site_hash';
		$this->expires_meta_key         = 'tl_' . $config->ns() . '_expires';
		$this->created_by_meta_key      = 'tl_' . $config->ns() . '_created_by';
	}

	/**
	 * Returns the object that finds support users.
	 *
	 * @since 1.13.0
	 *
	 * @return SupportUserQuery
	 */
	private function get_query() {

		if ( null === $this->query ) {
			$this->query = new SupportUserQuery( $this->config, $this->logging );
		}

		return $this->query;
	}

	/**
	 * Allow accessing limited private or protected properties with a magic method.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Name of property.
	 *
	 * @return string|null|SupportRole Value of property, if defined. If "role", returns SupportRole. Otherwise, null.
	 */
	public function __get( $name ) {

		// Allow accessing limited private variables.
		switch ( $name ) {
			case 'user_identifier_meta_key':
			case 'expires_meta_key':
			case 'created_by_meta_key':
				return $this->{$name};
			case 'role':
				if ( ! $this->role instanceof SupportRole ) {
					$this->role = new SupportRole( $this->config, $this->logging );
				}

				return $this->role;
		}

		return null;
	}

	/**
	 * Checks if a Support User for this vendor has already been created.
	 *
	 * @since 1.0.0
	 *
	 * @return int|false - WP User ID if support user exists, otherwise false.
	 */
	public function exists() {

		$user_ids = $this->get_ids();

		return empty( $user_ids ) ? false : $user_ids[0];
	}

	/**
	 * Returns whether the support user exists and has an expiration time in the future.
	 *
	 * @since 1.0.2
	 *
	 * @param WP_User|null $passed_user The user to check. Default: null (current user).
	 *
	 * @return bool True: Support user exists and has an expiration time in the future. False: Any of those things aren't true.
	 */
	public function is_active( $passed_user = null ) {

		$current_user = is_a( $passed_user, '\WP_User' ) ? $passed_user : wp_get_current_user();

		if ( ! $current_user->exists() ) {
			return false;
		}

		$expiration = $this->get_expiration( $current_user, false, true );

		if ( ! $expiration ) {
			return false;
		}

		if ( time() > (int) $expiration ) {
			return false;
		}

		return true;
	}

	/**
	 * Create the Support User.
	 *
	 * @since 1.0.0
	 *
	 * @uses wp_insert_user()
	 *
	 * @return int|WP_Error - Array with login response information if created, or WP_Error object if there was an issue.
	 */
	public function create() {

		$user_id = $this->exists();

		// Double-check that a user doesn't exist before trying to create a new one.
		if ( $user_id ) {
			$this->logging->log( 'Support User not created; already exists: User #' . $user_id, __METHOD__, 'notice' );

			return new \WP_Error( 'user_exists', sprintf( 'A user with the User ID %d already exists', $user_id ) );
		}

		$role = $this->role->get();

		if ( is_wp_error( $role ) ) {
			return $role;
		}

		$user_email                = $this->config->get_setting( 'vendor/email' );
		$allow_existing_user_match = false; // Fail if the user already exists and the email is unhashed.

		// Only treat the email as opt-in to existing-user reuse when the
		// integrator actually templated against the {hash} placeholder.
		// Without that, a second create() call should refuse to silently
		// re-bind to whatever WP user happens to share the address.
		if ( is_string( $user_email ) && false !== strpos( $user_email, '{hash}' ) && defined( 'LOGGED_IN_KEY' ) && defined( 'NONCE_KEY' ) ) {
			// The hash doesn't need to be secure, just persistent.
			$user_email                = str_replace( '{hash}', sha1( LOGGED_IN_KEY . NONCE_KEY . get_current_blog_id() ), $user_email );
			$allow_existing_user_match = true;
		}

		$user_id_of_email = email_exists( $user_email );

		if ( $user_id_of_email && $this->was_removed_from_site( $user_id_of_email, $allow_existing_user_match ) ) {
			return $this->add_back_to_site( $user_id_of_email, $role->name );
		}

		if ( $user_id_of_email ) {
			$this->logging->log( 'Support User not created; a user with that email already exists: ' . $user_email, __METHOD__, 'warning' );

			// Only allow the user to be created if the email is not hashed; that way, it's not possible to accidentally
			// create a user with the same email as an existing user.
			if ( ! $allow_existing_user_match ) {
				return new \WP_Error( 'email_exists', esc_html__( 'User not created; User with that email already exists', 'trustedlogin' ) );
			}

			// If the user already exists and the email matches the hash, use that user.
			return $user_id_of_email;
		}

		$user_data = array(
			'user_login'      => $this->generate_unique_username(),
			'user_email'      => $user_email,
			'user_pass'       => Encryption::get_random_hash( $this->logging ),
			'role'            => $role->name,
			'display_name'    => $this->config->get_setting( 'vendor/display_name', '' ),
			'user_registered' => gmdate( 'Y-m-d H:i:s' ),
		);

		$new_user_id = wp_insert_user( $user_data );

		if ( is_wp_error( $new_user_id ) ) {
			$this->logging->log( 'Error: User not created because: ' . $new_user_id->get_error_message(), __METHOD__, 'error' );

			return $new_user_id;
		}

		$this->logging->log( 'Support User #' . $new_user_id, __METHOD__, 'info' );

		return $new_user_id;
	}

	/**
	 * Whether an account on the network is a support user of this namespace whom somebody removed from the current site.
	 *
	 * WordPress keeps the account when a site administrator removes or deletes a user on a multisite network. A support
	 * user with access to another site doesn't count: a new grant would replace the identifier they log in with there.
	 *
	 * @since 1.13.0
	 *
	 * @param int  $user_id        The user with the support user's email address.
	 * @param bool $has_site_email Whether that address is only used for support users of this site.
	 *
	 * @return bool
	 */
	private function was_removed_from_site( $user_id, $has_site_email ) {

		if ( ! is_multisite() || SupportUserQuery::is_on_site( $user_id ) ) {
			return false;
		}

		$is_support_user = $has_site_email || get_user_option( $this->user_identifier_meta_key, $user_id );

		return $is_support_user && ! $this->get_query()->has_expiration_on_another_site( $user_id );
	}

	/**
	 * Adds a removed support user back to the current site, where WordPress kept their posts.
	 *
	 * @since 1.13.0
	 *
	 * @param int    $user_id   The removed support user.
	 * @param string $role_name Role on this site.
	 *
	 * @return int|WP_Error The same user ID, or the reason WordPress refused.
	 */
	private function add_back_to_site( $user_id, $role_name ) {

		$other_sites = get_blogs_of_user( $user_id, true );

		// What the user set up during the removed access must not open the new one. A member of another site keeps it.
		if ( empty( $other_sites ) ) {
			$password = Encryption::get_random_hash( $this->logging );

			if ( is_wp_error( $password ) ) {
				return $password;
			}

			wp_set_password( $password, $user_id );
			\WP_Session_Tokens::get_instance( $user_id )->destroy_all();

			if ( class_exists( 'WP_Application_Passwords' ) ) {
				$deleted = \WP_Application_Passwords::delete_all_application_passwords( $user_id );

				if ( is_wp_error( $deleted ) ) {
					return $deleted;
				}
			}
		}

		// Until setup() stores the new expiry, the hourly cleanup must not take this user for one whose access has ended.
		$this->store_expiration( $user_id, time() + self::RECONCILE_GRACE_PERIOD );

		$added = add_user_to_blog( get_current_blog_id(), $user_id, $role_name );

		if ( is_wp_error( $added ) ) {
			delete_user_option( $user_id, $this->expires_meta_key );

			return $added;
		}

		$this->added_back_user_id = (int) $user_id;

		return $user_id;
	}

	/**
	 * Takes a support user that {@see create()} added back off the current site again, after a grant that failed.
	 *
	 * The account and its posts are older than the grant, so they stay.
	 *
	 * @since 1.13.0
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool False when create() made this account, or never saw it.
	 */
	public function undo_add_back( $user_id ) {

		if ( ! $this->added_back_user_id || (int) $user_id !== $this->added_back_user_id ) {
			return false;
		}

		remove_user_from_blog( $user_id, get_current_blog_id() );
		delete_user_option( $user_id, $this->expires_meta_key );
		$this->added_back_user_id = 0;

		return true;
	}

	/**
	 * Returns the locale to give a support user who is logging in.
	 *
	 * The agent's own language comes first, then the `support_user/locale` setting, then the site's language.
	 *
	 * @since 1.12.0
	 *
	 * @param string $requested_locale The agent's locale, as sent by the vendor's site.
	 *
	 * @return string A WordPress locale such as "en_US", or an empty string to use the site's language.
	 */
	private function get_login_locale( $requested_locale ) {

		$requested_locale = Utils::sanitize_locale( $requested_locale );

		$locale = $this->find_usable_locale( $requested_locale );

		if ( '' === $locale ) {
			$locale = $this->config->get_setting( 'support_user/locale' );
		}

		/**
		 * Filter: The language a support user sees in the WordPress admin. Runs each time a support user logs in.
		 *
		 * @since 1.12.0
		 *
		 * @param string $locale           WordPress locale (e.g. "en_US" or "de_DE_formal"). An empty string uses the site's language.
		 * @param Config $config           The TrustedLogin configuration.
		 * @param string $requested_locale The agent's locale, as sent by the vendor's site. An empty string when none was sent or it was not a valid locale.
		 */
		$locale = apply_filters( 'trustedlogin/' . $this->config->ns() . '/support_user/locale', $locale, $this->config, $requested_locale );

		$sanitized_locale = Utils::sanitize_locale( $locale );

		if ( '' === $sanitized_locale && ! empty( $locale ) ) {
			$this->logging->log( 'The support_user/locale value is not a WordPress locale such as "en_US"; using the site\'s language.', __METHOD__, 'warning' );
		}

		return $sanitized_locale;
	}

	/**
	 * Returns the closest match for a locale that this site can show.
	 *
	 * @since 1.12.0
	 *
	 * @param string $locale A sanitized locale, or an empty string.
	 *
	 * @return string A locale, or an empty string when the site doesn't have the language.
	 */
	private function find_usable_locale( $locale ) {

		if ( '' === $locale ) {
			return '';
		}

		$installed_locales = (array) get_available_languages();

		if ( in_array( $locale, $installed_locales, true ) ) {
			return $locale;
		}

		$language = strtok( $locale, '_' );

		// WordPress is written in English and shows it when a locale's files are missing.
		if ( 'en' === $language ) {
			return $locale;
		}

		foreach ( array_merge( array( get_locale() ), $installed_locales ) as $site_locale ) {
			$site_language = strtok( $site_locale, '_' );

			if ( $site_language === $language ) {
				return $site_locale;
			}
		}

		return '';
	}

	/**
	 * Always return a unique username
	 *
	 * @since 1.0.0
	 *
	 * @return string Username, with possible number trailing, if clashes exist.
	 */
	private function generate_unique_username() {

		// translators: %s is replaced with the name of the software developer (e.g. "Acme Widgets").
		$username = sprintf( esc_html__( '%s Support', 'trustedlogin' ), $this->config->get_setting( 'vendor/title' ) );

		if ( ! username_exists( $username ) ) {
			return $username;
		}

		$i            = 2;
		$new_username = $username;
		while ( username_exists( $new_username ) ) {
			$new_username = sprintf( '%s %d', $username, $i++ );
		}

		return $new_username;
	}

	/**
	 * Returns the site secret ID connected to the support user.
	 *
	 * @since 1.0.0
	 *
	 * @param string $user_identifier The hash to identify the user.
	 *
	 * @return string|WP_Error|null Returns the secret ID. WP_Error if there was a problem generating any hashes. Null: No users were found using that user identifier.
	 */
	public function get_secret_id( $user_identifier ) {

		$user = $this->get( $user_identifier );

		if ( is_null( $user ) ) {
			return null;
		}

		$site_identifier_hash = $this->get_site_hash( $user );

		if ( is_wp_error( $site_identifier_hash ) ) {
			return $site_identifier_hash;
		}

		$endpoint = new Endpoint( $this->config, $this->logging );

		return $endpoint->generate_secret_id( $site_identifier_hash );
	}

	/**
	 * Logs in a support user, if any exist at $user_identifier and haven't expired yet
	 *
	 * If the user access has expired, deletes the user with {@see SupportUser::delete()}
	 *
	 * @since 1.0.0
	 * @since 1.12.0 Added the `$requested_locale` parameter.
	 *
	 * @param string $user_identifier  Unique identifier for support user before being hashed.
	 * @param string $requested_locale Optional. The agent's locale, as sent by the vendor's site. Default: empty string.
	 *
	 * @return true|WP_Error
	 */
	public function maybe_login( $user_identifier, $requested_locale = '' ) {

		$support_user = $this->get( $user_identifier );

		if ( empty( $support_user ) ) {
			// Never log the raw identifier — attackers can POST arbitrary
			// bytes as the identifier (including HTML payloads) hoping the
			// operator opens the resulting .log file in a browser. Hash it.
			$identifier_hash = Encryption::hash( (string) $user_identifier );
			$loggable_hash   = is_wp_error( $identifier_hash ) ? '[hash-failed]' : $identifier_hash;

			$this->logging->log( 'Support user not found at identifier hash ' . $loggable_hash, __METHOD__, 'notice' );

			return new \WP_Error( 'user_not_found', sprintf( 'Support user not found at identifier hash %s.', $loggable_hash ) );
		}

		$is_active = $this->is_active( $support_user );

		// This user has expired, but the cron didn't run...
		if ( ! $is_active ) {
			$expires = $this->get_expiration( $support_user, false, true );

			$this->logging->log( 'The user was supposed to expire on ' . $expires . '; revoking now.', __METHOD__, 'warning' );

			$this->delete( $user_identifier, true, true );

			return new \WP_Error( 'access_expired', 'The user was supposed to expire on ' . $expires . '; revoking now.' );
		}

		$this->login( $support_user, $requested_locale );

		return true;
	}

	/**
	 * Processes login (with extra logging) and triggers the 'trustedlogin/{ns}/login' hook
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User $support_user     The support user to log in.
	 * @param string  $requested_locale The agent's locale, as sent by the vendor's site.
	 */
	private function login( WP_User $support_user, $requested_locale ) {

		if ( ! $support_user->exists() ) {
			$this->logging->log( sprintf( 'Login failed: Support User #%d does not exist.', $support_user->ID ), __METHOD__, 'error' );

			return;
		}

		// All agents share one support user, so each login sets the language again. WordPress reads this meta key since 4.7.
		update_user_meta( $support_user->ID, 'locale', $this->get_login_locale( $requested_locale ) );

		$expires_in = (int) $this->get_expiration( $support_user ) - time();

		// WordPress itself ends the session when access expires, also while the vendor's plugin is inactive.
		$end_session_at_expiry = function ( $length ) use ( $expires_in ) {
			return min( $length, $expires_in );
		};

		wp_set_current_user( $support_user->ID, $support_user->user_login );

		add_filter( 'auth_cookie_expiration', $end_session_at_expiry, PHP_INT_MAX );
		wp_set_auth_cookie( $support_user->ID );
		remove_filter( 'auth_cookie_expiration', $end_session_at_expiry, PHP_INT_MAX );

		/** Run the hook that fires after a user logs in to trigger any necessary actions. From {@see wp_signon()}. */
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		do_action( 'wp_login', $support_user->user_login, $support_user );

		$this->logging->log( sprintf( 'Support User #%d logged in', $support_user->ID ), __METHOD__, 'notice' );

		/**
		 * Action run when TrustedLogin has logged-in
		 *
		 * @since 1.0.0
		 */
		do_action(
			'trustedlogin/' . $this->config->ns() . '/logged_in',
			array(
				'url'    => get_site_url(),
				'action' => 'logged_in',
			)
		);
	}

	/**
	 * Helper Function: Get the generated support user(s).
	 *
	 * @since 1.0.0
	 *
	 * @param string $user_identifier_or_hash Unique identifier for support user before being hashed or the hash itself.
	 *
	 * @return WP_User|null WP_User if found; null if not.
	 */
	public function get( $user_identifier_or_hash = '' ) {

		if ( empty( $user_identifier_or_hash ) ) {
			return null;
		}

		$user_identifier_hash = $user_identifier_or_hash;

		// When passed in the endpoint URL, the unique ID will be the raw value, not the hash.
		if ( strlen( $user_identifier_or_hash ) > 32 ) {
			$user_identifier_hash = Encryption::hash( $user_identifier_or_hash );
		}

		$user_id = array_search( $user_identifier_hash, $this->get_query()->get_identifiers(), true );

		return $user_id ? get_userdata( $user_id ) : null;
	}

	/**
	 * Returns the expiration for user access as either a human-readable string or timestamp.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User $user The user we're checking.
	 * @param bool    $human_readable Whether to show expiration as a human_time_diff()-formatted string. Default: false.
	 * @param bool    $gmt Retained for compatibility. Durations use Unix timestamps in every timezone.
	 *
	 * @return int|string|false False if no expiration is set. Expiration timestamp if $human_readable is false. Time diff if $human_readable is true.
	 */
	public function get_expiration( WP_User $user, $human_readable = false, $gmt = false ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Keep the public signature for named arguments.

		$expiration = get_user_option( $this->expires_meta_key, $user->ID );

		if ( ! $expiration ) {
			return false;
		}

		return $human_readable ? human_time_diff( time(), $expiration ) : $expiration;
	}

	/**
	 * Get all users with the support role.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_User[]
	 */
	public function get_all() {
		return array_map( 'get_userdata', $this->get_ids() );
	}

	/**
	 * Returns the IDs of users who hold this namespace's identifier.
	 *
	 * @since 1.12.0
	 *
	 * @param bool $network_wide On multisite, include users who are not members of the current site. Default: false.
	 *
	 * @return int[]
	 */
	public function get_ids( $network_wide = false ) {
		return array_keys( $this->get_query()->get_identifiers( $network_wide ) );
	}

	/**
	 * Returns the identifiers of support users on the current site whose
	 * access is no longer valid.
	 *
	 * A user with no expiration counts as expired. Older grants can lack an
	 * expiry when scheduling failed. Users registered within
	 * RECONCILE_GRACE_PERIOD are skipped while their grant may still be syncing.
	 *
	 * The expiration is stored per site, so a member of several sites is
	 * judged by the site that holds it.
	 *
	 * @since 1.11.0
	 *
	 * @return string[] User identifier hashes.
	 */
	public function get_expired_identifiers() {

		$identifiers = array();

		foreach ( $this->get_query()->get_identifiers() as $user_id => $user_identifier ) {
			$support_user = get_userdata( $user_id );

			if ( $this->is_active( $support_user ) ) {
				continue;
			}

			$registered = strtotime( $support_user->user_registered . ' UTC' );

			if ( $registered && $registered > time() - self::RECONCILE_GRACE_PERIOD ) {
				continue;
			}

			$identifiers[] = $user_identifier;
		}

		return $identifiers;
	}

	/**
	 * Whether a user on this site holds the cloned support role. A grant in
	 * progress holds it before its identifier meta is written. Always false
	 * for a stock role, which ordinary users hold too.
	 *
	 * @since 1.11.0
	 *
	 * @return bool
	 */
	private function cloned_role_has_users() {

		if ( ! $this->config->get_setting( 'clone_role' ) ) {
			return false;
		}

		return null !== $this->get_query()->get_user_id_with_role( $this->role->get_name() );
	}

	/**
	 * Returns the first support user active on the site, if any.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_User|null
	 */
	public function get_first() {
		$support_users = $this->get_all();

		if ( $support_users ) {
			return $support_users[0];
		}

		return null;
	}

	/**
	 * Deletes support user(s) with options to delete the TrustedLogin-created user role and endpoint as well
	 *
	 * @since 1.0.0
	 * @since 1.13.0 Returns a `support_user_not_deleted` error when the support user is still on this site.
	 *
	 * @used-by SupportUser::maybe_login() Called when user access has expired, but the cron didn't run...
	 * @used-by Revoker::revoke()
	 *
	 * On multisite the user is removed from the current site, and deleted from
	 * the network only once they belong to no other site.
	 *
	 * The cloned role is kept while another user on this site holds it, and
	 * the endpoint while any support user of this namespace exists on the
	 * network. Both cases are logged.
	 *
	 * @param string $user_identifier Unique identifier of the user to delete.
	 * @param bool   $delete_role Should the TrustedLogin-created user role be deleted also? Default: `true`.
	 * @param bool   $delete_endpoint Should the TrustedLogin endpoint for the site be deleted also? Default: `true`.
	 *
	 * @return bool|WP_Error True: the user is no longer on this site; false: there are no support users matching $user_identifier; WP_Error: the user is still on this site.
	 */
	public function delete( $user_identifier = '', $delete_role = true, $delete_endpoint = true ) {

		// Needed to ensure wp_delete_user() exists.
		require_once ABSPATH . 'wp-admin/includes/user.php';

		// Needed so wpmu_delete_user() is callable on multisite. Without
		// this, deletion only clears per-site usermeta and the user
		// record persists in the network wp_users table — the next
		// grant attempt collides via email_exists() and the leaked
		// network row is never cleaned up. The function is admin-only
		// in WP\'s standard load order, but revoke-via-URL fires from
		// admin_init before WP has loaded ms.php on its own.
		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}

		$user = $this->get( $user_identifier );

		if ( empty( $user ) ) {
			return false;
		}

		$reassign_id_or_null = $this->get_reassign_user_id( $user->ID );

		$this->logging->log( 'Processing user ID ' . $user->ID, __METHOD__, 'debug' );

		// Remove auto-cleanup hook.
		$hook = 'trustedlogin/' . $this->config->ns() . '/access/revoke';
		wp_clear_scheduled_hook( $hook, array( $user_identifier ) );
		wp_clear_scheduled_hook( $hook, array( $user_identifier, 'expiry' ) );

		// On multisite this removes the user from the current site only,
		// reassigning their posts here.
		$deleted = wp_delete_user( $user->ID, $reassign_id_or_null );

		$still_present = SupportUserQuery::is_on_site( $user->ID );
		if ( $still_present ) {
			return new WP_Error( 'support_user_not_deleted', esc_html__( 'The support user was not deleted.', 'trustedlogin' ) );
		}

		$wpmu_deleted = false;

		if ( $deleted && is_multisite() ) {
			$wpmu_deleted = $this->maybe_delete_from_network( $user->ID );
		}

		if ( $deleted ) {
			$message = 'User: ' . $user->ID . ' deleted.';

			if ( $wpmu_deleted ) {
				$message .= ' Also deleted from the Multisite network.';
			} elseif ( is_multisite() ) {
				$message .= ' Kept on the network: the user still belongs to other sites.';
			}

			$this->logging->log( $message, __METHOD__, 'info' );
		} else {
			$this->logging->log( 'User: ' . $user->ID . ' was NOT deleted.', __METHOD__, 'error' );
		}

		// A grant in progress holds the role before its identifier meta is written.
		$role_in_use = $delete_role && $this->cloned_role_has_users();

		if ( $role_in_use ) {
			$this->logging->log( 'The support role was kept: another user on this site holds it.', __METHOD__, 'notice' );
		} elseif ( $delete_role ) {
			$this->role->delete();
		}

		// The endpoint is one network-wide option.
		$endpoint_in_use = $delete_endpoint && array() !== $this->get_ids( true );

		if ( $endpoint_in_use ) {
			$this->logging->log( 'The login endpoint was kept: a support user still exists on the network.', __METHOD__, 'notice' );
		} elseif ( $delete_endpoint ) {
			$endpoint = new Endpoint( $this->config, $this->logging );
			$endpoint->delete();
		}

		$remaining_user = $this->get( $user_identifier );

		if ( empty( $remaining_user ) ) {
			return (bool) $deleted;
		}

		if ( $remaining_user->ID === $user->ID ) {
			$this->logging->log( 'User #' . $user->ID . ' was not removed', __METHOD__, 'error' );

			return new WP_Error( 'support_user_not_deleted', esc_html__( 'The support user was not deleted.', 'trustedlogin' ) );
		}

		// A concurrent grant can create a new support user with this identifier after the first lookup.
		return $this->delete( $user_identifier, $delete_role, $delete_endpoint );
	}

	/**
	 * Deletes a user from the network once they belong to no site, archived,
	 * spam and deleted sites included. {@see wpmu_delete_user()} deletes a
	 * member's posts on every site without reassigning them. A user who
	 * stays loses this namespace's per-site options for the current site,
	 * and stops being a support user unless another site holds their grant.
	 *
	 * @since 1.11.0
	 *
	 * @param int $user_id User already removed from the current site.
	 *
	 * @return bool True when the user was deleted from the network.
	 */
	public function maybe_delete_from_network( $user_id ) {

		$remaining_sites = get_blogs_of_user( $user_id, true );

		if ( ! empty( $remaining_sites ) ) {
			delete_user_option( $user_id, $this->expires_meta_key );
			delete_user_option( $user_id, 'tl_' . $this->config->ns() . '_revoke_id' );
			delete_user_option( $user_id, $this->created_by_meta_key );

			// The identifier is network-wide; left in place, the other sites'
			// sweeps would treat this member as an expired support user.
			$has_other_grant = $this->get_query()->has_expiration_on_another_site( $user_id );
			if ( ! $has_other_grant ) {
				delete_user_option( $user_id, $this->user_identifier_meta_key, true );
				delete_user_option( $user_id, $this->site_hash_meta_key, true );
			}

			return false;
		}

		if ( ! \function_exists( 'wpmu_delete_user' ) ) {
			return false;
		}

		return (bool) wpmu_delete_user( $user_id );
	}

	/**
	 * Get the ID of the best-guess appropriate admin user
	 *
	 * @since 1.0.0
	 * @since 1.12.0 Added the `$user_id` parameter.
	 *
	 * @param int $user_id The user being deleted, who can be an administrator too.
	 *
	 * @return int|null User ID if there is another admin, null if not
	 */
	private function get_reassign_user_id( $user_id ) {

		if ( ! $this->config->get_setting( 'reassign_posts' ) ) {
			return null;
		}

		// TODO: Add a filter to modify who gets auto-reassigned.
		$reassign_id = $this->get_query()->get_user_id_with_role( 'administrator', $user_id );

		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
		$this->logging->log( 'Reassign user ID: ' . var_export( $reassign_id, true ), __METHOD__, 'info' );

		return $reassign_id;
	}

	/**
	 * Schedules cron job to auto-revoke, adds user meta with unique ids
	 *
	 * @since 1.0.0
	 *
	 * @param int       $user_id ID of generated support user.
	 * @param string    $site_identifier_hash The unique identifier for the WP_User {@see Encryption::get_random_hash()}.
	 * @param int|false $expiration_timestamp Timestamp when user will be removed. False if no expiration.
	 * @param Cron      $cron The Cron object for handling scheduling.
	 *
	 * @return string|WP_Error Value of $identifier_meta_key if worked; empty string or WP_Error if not.
	 */
	public function setup( $user_id, $site_identifier_hash, $expiration_timestamp, Cron $cron ) {

		if ( $expiration_timestamp && is_int( $expiration_timestamp ) ) {
			// The login check and hourly sweep need the expiry even when WordPress refuses the timer.
			$stored = $this->store_expiration( $user_id, $expiration_timestamp );
			if ( ! $stored ) {
				return new WP_Error( 'expiration_not_saved', __( 'The access expiration could not be saved.', 'trustedlogin' ) );
			}
			$cron->schedule( $expiration_timestamp, $site_identifier_hash );
		}

		$user_identifier = Encryption::hash( $site_identifier_hash );

		if ( is_wp_error( $user_identifier ) ) {
			return $user_identifier;
		}

		update_user_option( $user_id, $this->site_hash_meta_key, $site_identifier_hash, true );
		update_user_option( $user_id, $this->user_identifier_meta_key, $user_identifier, true );
		update_user_option( $user_id, $this->created_by_meta_key, get_current_user_id() );

		// Make extra sure that the identifier was saved. Otherwise, things won't work!
		return get_user_option( $this->user_identifier_meta_key, $user_id );
	}

	/**
	 * WordPress returns false both for an unchanged expiry and a failed write.
	 *
	 * @since 1.13.0
	 *
	 * @param int $user_id              Support user on this site.
	 * @param int $expiration_timestamp Unix timestamp.
	 *
	 * @return bool
	 */
	private function store_expiration( $user_id, $expiration_timestamp ) {
		update_user_option( $user_id, $this->expires_meta_key, $expiration_timestamp );
		return (int) get_user_option( $this->expires_meta_key, $user_id ) === $expiration_timestamp;
	}

	/**
	 * Updates the scheduled cron job to auto-revoke and updates the Support User's meta.
	 *
	 * @since 1.0.0
	 *
	 * @param int       $user_id ID of generated support user.
	 * @param string    $site_identifier_hash The unique identifier for the WP_User created {@see Encryption::get_random_hash()}.
	 * @param int       $expiration_timestamp Timestamp when user will be removed. Throws error if null/empty.
	 * @param Cron|null $cron Optional. The Cron object for handling scheduling. Defaults to null.
	 *
	 * @return true|WP_Error True if worked, WP_Error if not.
	 */
	public function extend( $user_id, $site_identifier_hash, $expiration_timestamp = null, $cron = null ) {

		if ( ! $user_id || ! $site_identifier_hash || ! $expiration_timestamp ) {
			return new \WP_Error( 'missing_action_parameter', 'Error extending Support User access, missing required parameter.' );
		}

		if ( ! $cron instanceof Cron ) {
			// Avoid a Fatal error if `$cron` parameter is not provided.
			$cron = new Cron( $this->config, $this->logging );
		}

		$legacy_cron = ! method_exists( $cron, 'queue_saas_revoke' );
		$rescheduled = $legacy_cron
			? $this->replace_legacy_timer( $site_identifier_hash, $expiration_timestamp )
			: $cron->reschedule( $expiration_timestamp, $site_identifier_hash );

		if ( $rescheduled ) {
			$stored = $this->store_expiration( $user_id, $expiration_timestamp );
			if ( ! $stored ) {
				return new WP_Error( 'expiration_not_saved', __( 'The access expiration could not be saved.', 'trustedlogin' ) );
			}

			return true;
		}

		return new \WP_Error( 'extend_failed', __( 'The access expiration could not be rescheduled.', 'trustedlogin' ) );
	}

	/**
	 * A shared PHP prefix can load a Cron that only knows one-argument timers.
	 * Clear either format and verify the replacement even on WordPress versions
	 * whose scheduling functions return null on success.
	 *
	 * @param string $site_hash Site identifier.
	 * @param int    $expires   New expiry.
	 * @return bool
	 */
	private function replace_legacy_timer( $site_hash, $expires ) {
		$hash = Encryption::hash( $site_hash );
		if ( is_wp_error( $hash ) ) {
			return false;
		}

		$hook = 'trustedlogin/' . $this->config->ns() . '/access/revoke';
		$args = array( $hash, 'expiry' );
		foreach ( array( array( $hash ), $args ) as $timer ) {
			$cleared = wp_clear_scheduled_hook( $hook, $timer );
			$failed  = false === $cleared || wp_next_scheduled( $hook, $timer );
			if ( $failed ) {
				return false;
			}
		}

		wp_schedule_single_event( $expires, $hook, $args );
		return false !== wp_next_scheduled( $hook, $args );
	}

	/**
	 * Returns the unique identifier for a user, stored in user meta.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User|int $user_id_or_object User ID or User object.
	 *
	 * @return string|WP_Error User unique identifier if success; WP_Error if $user is not int or WP_User.
	 */
	public function get_user_identifier( $user_id_or_object ) {

		if ( empty( $this->user_identifier_meta_key ) ) {
			$this->logging->log( 'The meta key to identify users is not set.', __METHOD__, 'error' );

			return new \WP_Error( 'missing_meta_key', 'The SupportUser object has not been properly instantiated.' );
		}

		if ( $user_id_or_object instanceof WP_User ) {
			$user_id = $user_id_or_object->ID;
		} elseif ( is_int( $user_id_or_object ) ) {
			$user_id = $user_id_or_object;
		} else {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			$this->logging->log( 'The $user_id_or_object value must be int or WP_User: ' . var_export( $user_id_or_object, true ), __METHOD__, 'error' );

			return new \WP_Error( 'invalid_type', '$user must be int or WP_User' );
		}

		return get_user_option( $this->user_identifier_meta_key, $user_id );
	}

	/**
	 * Returns the site identifier hash for a user.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_User|int $user_id_or_object User ID or User object.
	 *
	 * @return string|WP_Error User unique identifier if success; WP_Error if $user is not int or WP_User.
	 */
	public function get_site_hash( $user_id_or_object ) {

		if ( empty( $this->site_hash_meta_key ) ) {
			$this->logging->log( 'The constructor has not been properly instantiated; the site_hash_meta_key property is not set.', __METHOD__, 'error' );

			return new \WP_Error( 'missing_meta_key', 'The SupportUser object has not been properly instantiated.' );
		}

		if ( $user_id_or_object instanceof WP_User ) {
			$user_id = $user_id_or_object->ID;
		} elseif ( is_int( $user_id_or_object ) ) {
			$user_id = $user_id_or_object;
		} else {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			$this->logging->log( 'The $user_id_or_object value must be int or WP_User: ' . var_export( $user_id_or_object, true ), __METHOD__, 'error' );

			return new \WP_Error( 'invalid_type', '$user must be int or WP_User' );
		}

		return get_user_option( $this->site_hash_meta_key, $user_id );
	}

	/**
	 * Returns admin URL to revoke support user
	 *
	 * @uses SupportUser::get_user_identifier()
	 *
	 * @since 1.0.0
	 * @since 1.1 Removed second parameter $current_url.
	 *
	 * @param WP_User|int|string $user User object, user ID, or "all". If "all", will revoke all users.
	 *
	 * @return string|false Unsanitized nonce URL to revoke support user. If not able to retrieve user identifier, returns false.
	 */
	public function get_revoke_url( $user ) {

		// If "all", will revoke all support users.
		if ( 'all' === $user ) {
			$user_identifier = 'all';
		} else {
			$user_identifier = $this->get_user_identifier( $user );
		}

		if ( ! $user_identifier || is_wp_error( $user_identifier ) ) {
			return false;
		}

		$revoke_url = add_query_arg(
			array(
				Endpoint::REVOKE_SUPPORT_QUERY_PARAM => $this->config->ns(),
				self::ID_QUERY_PARAM                 => $user_identifier,
				// Bind nonce to the target identifier so a nonce for
				// user A can't be swapped to revoke user B.
				'_wpnonce'                           => wp_create_nonce( Endpoint::REVOKE_SUPPORT_QUERY_PARAM . '|' . $user_identifier ),
			),
			admin_url()
		);

		$this->logging->log( "revoke_url: $revoke_url", __METHOD__, 'debug' );

		return $revoke_url;
	}
}
