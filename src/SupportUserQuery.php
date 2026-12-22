<?php
/**
 * Class SupportUserQuery
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2026 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_User_Query;

/**
 * Finds one namespace's support users, also when other plugins change user queries.
 *
 * @since 1.13.0
 */
final class SupportUserQuery {

	/**
	 * Logging instance.
	 *
	 * @since 1.13.0
	 *
	 * @var Logging
	 */
	private $logging;

	/**
	 * The user meta key that holds the identifier.
	 *
	 * @since 1.13.0
	 *
	 * @var string
	 */
	private $identifier_meta_key;

	/**
	 * The user meta key that holds the time access expires.
	 *
	 * @since 1.13.0
	 *
	 * @var string
	 */
	private $expires_meta_key;

	/**
	 * Per-site grant creator, also present on legacy grants without an expiry.
	 *
	 * @since 1.13.0
	 * @var string
	 */
	private $creator_meta_key;

	/**
	 * SupportUserQuery constructor.
	 *
	 * @since 1.13.0
	 *
	 * @param Config  $config  Config instance.
	 * @param Logging $logging Logging instance.
	 */
	public function __construct( Config $config, Logging $logging ) {
		$this->logging             = $logging;
		$this->identifier_meta_key = 'tl_' . $config->ns() . '_id';
		$this->expires_meta_key    = 'tl_' . $config->ns() . '_expires';
		$this->creator_meta_key    = 'tl_' . $config->ns() . '_created_by';
	}

	/**
	 * Returns whether a user is a support user whose expiration time on this site has passed.
	 *
	 * Safe to call while WordPress is looking up the current user: it runs no filter a vendor hooks.
	 *
	 * @since 1.13.0
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool False also for users who aren't support users and for support users with no expiration time.
	 */
	public function has_expired( $user_id ) {

		// Most logged-in users are not support users, and this check is faster than get_user_option().
		if ( ! metadata_exists( 'user', $user_id, $this->identifier_meta_key ) ) {
			return false;
		}

		$expiration = get_user_option( $this->expires_meta_key, $user_id );

		if ( ! $expiration || time() <= (int) $expiration ) {
			return false;
		}

		$identifier = get_user_option( $this->identifier_meta_key, $user_id );

		return is_string( $identifier ) && '' !== $identifier;
	}

	/**
	 * Returns the identifiers of the users who hold one for this namespace, keyed by user ID.
	 *
	 * Another plugin can change the query's SQL or answer the query itself, so each user it returns
	 * is checked. The identifier is stored for the whole network, so on multisite the check includes
	 * membership of the current site.
	 *
	 * @since 1.13.0
	 *
	 * @param bool $network_wide On multisite, include users who are not members of the current site. Default: false.
	 *
	 * @return array<int, string>
	 */
	public function get_identifiers( $network_wide = false ) {
		global $wpdb;

		$args = array(
			'number'       => 0, // Every user. WordPress 4.3 and older can't run a query with -1.
			'meta_key'     => $this->identifier_meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
			'meta_compare' => 'EXISTS',
			'meta_value'   => '', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
		);

		if ( $network_wide && is_multisite() ) {
			$args['blog_id'] = 0;
		}

		$user_ids         = $this->get_user_ids( $args );
		$identifiers      = array();
		$check_membership = is_multisite() && ! $network_wide;

		// Loads the users and their meta in two queries, however many there are.
		cache_users( $user_ids );

		foreach ( $user_ids as $user_id ) {
			if ( $check_membership && ! self::is_on_site( $user_id ) ) {
				continue;
			}

			$identifier = get_user_option( $this->identifier_meta_key, $user_id );

			$valid_identifier = is_string( $identifier ) && '' !== $identifier;
			if ( ! $valid_identifier ) {
				continue;
			}

			$belongs_elsewhere = $check_membership && ! get_user_option( $this->expires_meta_key, $user_id )
				&& ! metadata_exists( 'user', $user_id, $wpdb->get_blog_prefix() . $this->creator_meta_key )
				&& $this->has_expiration_on_another_site( $user_id );
			if ( ! $belongs_elsewhere ) {
				$identifiers[ $user_id ] = $identifier;
			}
		}

		return $identifiers;
	}

	/**
	 * Checks the account or site membership independently of the support identifier.
	 *
	 * @since 1.13.0
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public static function is_on_site( $user_id ) {
		global $wpdb;

		$multisite = is_multisite();
		if ( $multisite ) {
			return metadata_exists( 'user', $user_id, $wpdb->get_blog_prefix() . 'capabilities' );
		}

		return (bool) get_userdata( $user_id );
	}

	/**
	 * Checks the cached membership and expiry keys, including archived sites.
	 *
	 * @since 1.13.0
	 *
	 * @param int $user_id User ID.
	 *
	 * @return bool
	 */
	public function has_expiration_on_another_site( $user_id ) {
		global $wpdb;

		$meta    = get_user_meta( $user_id );
		$current = $wpdb->get_blog_prefix() . $this->expires_meta_key;
		$pattern = '/^(' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:[0-9]+_)?)' . preg_quote( $this->expires_meta_key, '/' ) . '$/D';

		foreach ( $meta as $key => $values ) {
			$skip = $key === $current || empty( $values[0] );
			if ( $skip ) {
				continue;
			}

			$other_site = preg_match( $pattern, $key, $matches );
			if ( $other_site && isset( $meta[ $matches[1] . 'capabilities' ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns the newest user on this site who holds a role.
	 *
	 * Another plugin can change a query's SQL or answer the query itself, so each user's role is checked.
	 *
	 * @since 1.13.0
	 *
	 * @param string $role             Role name.
	 * @param int    $excluded_user_id A user to skip. Default: 0 (none).
	 *
	 * @return int|null User ID, or null if nobody else holds the role.
	 */
	public function get_user_id_with_role( $role, $excluded_user_id = 0 ) {

		$user_ids = $this->get_user_ids(
			array(
				'role'    => $role,
				'orderby' => 'registered',
				'order'   => 'DESC',
			)
		);

		foreach ( $user_ids as $user_id ) {
			$user = get_userdata( $user_id );

			if ( $user && $user_id !== $excluded_user_id && ! empty( $user->caps[ $role ] ) ) {
				return $user_id;
			}
		}

		return null;
	}

	/**
	 * Runs a user query whose arguments other plugins cannot rewrite.
	 *
	 * Plugins that hook `pre_get_users` can replace arguments such as `meta_key`, for example
	 * to sort users by last login, and a support-user query would then match ordinary members.
	 * A callback on the last priority puts our arguments back, on our own query object only.
	 * Other plugins' callbacks still run first, and the query uses the same SQL and cache as get_users().
	 *
	 * @since 1.13.0
	 *
	 * @param array $args WP_User_Query arguments. `fields` is always `ID`.
	 *
	 * @return int[]
	 *
	 * @throws \Exception When a `pre_get_users` callback throws; our callbacks are removed first.
	 * @throws \Error     When a `pre_get_users` callback throws; our callbacks are removed first.
	 */
	private function get_user_ids( $args ) {
		global $wp_filter, $wpdb;

		$args['count_total'] = false;
		$args['fields']      = 'ID';

		// No arguments, so the constructor runs nothing yet.
		$query = new WP_User_Query();

		// WordPress 4.3 and older have no fill_query_vars(), so the arguments WordPress filled in are saved before other callbacks run.
		$filled_args = array();
		$save_args   = function ( $current_query ) use ( $query, &$filled_args ) {
			if ( $current_query === $query ) {
				$filled_args = $current_query->query_vars;
			}
		};

		$restore_args = function ( $current_query ) use ( $query, $args, &$filled_args ) {
			if ( $current_query === $query ) {
				// Bind query_vars to a new array so a shared array another plugin set stays untouched.
				$restored                  = method_exists( 'WP_User_Query', 'fill_query_vars' ) ? WP_User_Query::fill_query_vars( $args ) : $filled_args;
				$current_query->query_vars =& $restored;
			}
		};

		if ( ! method_exists( 'WP_User_Query', 'fill_query_vars' ) ) {
			add_action( 'pre_get_users', $save_args, - PHP_INT_MAX );
		}

		$priorities = array( PHP_INT_MAX );

		// On WordPress 4.6 and older, a callback that runs its own user query ends the hook after its priority.
		if ( ! class_exists( 'WP_Hook' ) && ! empty( $wp_filter['pre_get_users'] ) ) {
			$priorities = array_unique( array_merge( array_keys( $wp_filter['pre_get_users'] ), $priorities ) );
		}

		foreach ( $priorities as $priority ) {
			add_action( 'pre_get_users', $restore_args, $priority );
		}

		$thrown = null;

		try {
			$query->prepare_query( $args );
		} catch ( \Exception $exception ) {
			$thrown = $exception;
		} catch ( \Error $error ) {
			$thrown = $error;
		}

		remove_action( 'pre_get_users', $save_args, - PHP_INT_MAX );

		foreach ( $priorities as $priority ) {
			remove_action( 'pre_get_users', $restore_args, $priority );
		}

		if ( $thrown ) {
			throw $thrown;
		}

		// A callback added while the hook runs comes after ours, and can ask for another column.
		if ( 'ID' !== $query->get( 'fields' ) ) {
			$query->set( 'fields', 'ID' );
			$query->query_fields = "{$wpdb->users}.ID";
		}

		$queries_before = $wpdb->num_queries;

		$query->query();

		// Without a new query, the result came from the cache and last_error belongs to an earlier query.
		if ( $wpdb->num_queries > $queries_before && '' !== $wpdb->last_error ) {
			$this->logging->log( 'The user query failed: ' . $wpdb->last_error, __METHOD__, 'warning' );
		}

		$user_ids = array();

		foreach ( (array) $query->get_results() as $user ) {
			$user_ids[] = (int) ( isset( $user->ID ) ? $user->ID : $user );
		}

		return array_values( array_filter( $user_ids ) );
	}
}
