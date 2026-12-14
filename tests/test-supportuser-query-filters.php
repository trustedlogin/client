<?php
/**
 * Support-user lookups must not depend on other plugins' user-query filters.
 *
 * Some plugins change every user query on `pre_get_users`, for example to sort
 * users by their last login. Setting `meta_key` there replaces the identifier
 * key the SDK queries on, so a query for support users matched ordinary site
 * members. The Grant Support Access screen then listed a member as support
 * access with a Revoke button that did nothing (Help Scout 77147).
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class SupportUserQueryFiltersTest extends WP_UnitTestCase {

	const NS = 'query-filters-vendor';

	/**
	 * @var Config
	 */
	private $config;

	/**
	 * @var SupportUser
	 */
	private $support_user;

	public function setUp(): void {
		parent::setUp();

		$this->config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array(
					'api_key' => '0123456789abcdef',
				),
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => self::NS,
					'email'       => 'support@example.test',
					'website'     => 'https://example.test',
					'support_url' => 'https://example.test/support/',
				),
			)
		);

		$this->support_user = new SupportUser( $this->config, new Logging( $this->config ) );
	}

	public function tearDown(): void {
		remove_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );
		remove_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ), PHP_INT_MAX );
		remove_all_filters( 'users_pre_query' );
		remove_filter( 'pre_http_request', array( $this, 'fail_http_requests' ) );

		parent::tearDown();
	}

	/**
	 * What a login-tracking plugin does to every user query.
	 *
	 * @param \WP_User_Query $query The query being prepared.
	 */
	public function sort_users_by_last_login( $query ) {
		$query->set( 'meta_key', 'last_login' );
		$query->set( 'orderby', 'meta_value_num' );
		$query->set( 'order', 'DESC' );
	}

	/**
	 * Creates an ordinary site member who has logged in.
	 *
	 * @return int User ID.
	 */
	private function create_member() {
		$user_id = self::factory()->user->create( array( 'role' => 'editor' ) );

		update_user_meta( $user_id, 'last_login', time() );

		return $user_id;
	}

	/**
	 * Creates a support user the way SupportUser::setup() stores its identifier.
	 *
	 * @param bool $has_logged_in Whether the login-tracking plugin has recorded a login.
	 *
	 * @return array{0: int, 1: string} User ID and identifier hash.
	 */
	private function create_support_user( $has_logged_in = true ) {
		$user_id    = self::factory()->user->create( array( 'role' => 'editor' ) );
		$identifier = md5( wp_generate_uuid4() );

		update_user_option( $user_id, 'tl_' . self::NS . '_id', $identifier, true );

		if ( $has_logged_in ) {
			update_user_meta( $user_id, 'last_login', time() - 3600 );
		}

		return array( $user_id, $identifier );
	}

	public function test_get_all_lists_no_member_when_a_plugin_replaces_the_meta_key() {
		$this->create_member();
		$this->create_member();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->assertSame( array(), $this->support_user->get_all() );
		$this->assertFalse( $this->support_user->exists() );
	}

	public function test_get_all_lists_only_support_users_when_a_plugin_replaces_the_meta_key() {
		$this->create_member();
		list( $support_user_id ) = $this->create_support_user();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->assertSame( array( $support_user_id ), wp_list_pluck( $this->support_user->get_all(), 'ID' ) );
		$this->assertSame( $support_user_id, $this->support_user->exists() );
	}

	public function test_a_support_user_the_plugin_has_not_seen_log_in_is_still_found() {
		$this->create_member();
		list( $support_user_id ) = $this->create_support_user( false );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->assertSame( array( $support_user_id ), wp_list_pluck( $this->support_user->get_all(), 'ID' ) );
		$this->assertSame( $support_user_id, $this->support_user->exists() );
	}

	public function test_get_finds_the_support_user_by_identifier_when_a_plugin_replaces_the_meta_key() {
		$this->create_member();
		list( $support_user_id, $identifier ) = $this->create_support_user();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$found = $this->support_user->get( $identifier );

		$this->assertInstanceOf( 'WP_User', $found );
		$this->assertSame( $support_user_id, $found->ID );
	}

	public function test_lookups_are_unchanged_without_a_filtering_plugin() {
		$this->create_member();
		list( $first_id, $first_identifier ) = $this->create_support_user();
		list( $second_id )                   = $this->create_support_user( false );

		$expected = wp_list_pluck( get_users( array( 'include' => array( $first_id, $second_id ), 'orderby' => 'login' ) ), 'ID' );

		$this->assertSame( $expected, wp_list_pluck( $this->support_user->get_all(), 'ID' ) );
		$this->assertSame( $expected[0], $this->support_user->exists() );
		$this->assertSame( $first_id, $this->support_user->get( $first_identifier )->ID );
		$this->assertNull( $this->support_user->get( md5( 'not-an-identifier' ) ) );
	}

	public function test_uninstall_finds_only_support_users_when_a_plugin_replaces_the_meta_key() {
		$this->create_member();
		list( $support_user_id ) = $this->create_support_user();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$uninstaller = new Uninstaller( $this->config );
		$method      = new \ReflectionMethod( $uninstaller, 'support_user_ids' );
		$method->setAccessible( true );

		$this->assertSame( array( $support_user_id ), $method->invoke( $uninstaller ) );
		$this->assertSame( array( $support_user_id ), $method->invoke( $uninstaller, true ) );
	}

	public function test_network_uninstall_deletes_no_member_when_a_plugin_replaces_the_meta_key() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Deleting users who belong to no site runs only on multisite.' );
		}

		$member_id = $this->create_member();
		remove_user_from_blog( $member_id, get_current_blog_id() );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$uninstaller = new Uninstaller( $this->config );
		$method      = new \ReflectionMethod( $uninstaller, 'delete_unclaimed_support_users' );
		$method->setAccessible( true );

		$this->assertSame( 0, $method->invoke( $uninstaller ) );
		$this->assertInstanceOf( 'WP_User', get_userdata( $member_id ) );
	}

	// ---------------------------------------------------------------------
	// Helpers for the tests below.
	// ---------------------------------------------------------------------

	/**
	 * Keeps the uninstaller from calling the TrustedLogin service.
	 *
	 * @return \WP_Error
	 */
	public function fail_http_requests() {
		return new \WP_Error( 'offline', 'No network access in tests.' );
	}

	/**
	 * Calls a private method.
	 *
	 * @param object $instance The object.
	 * @param string $name   Method name.
	 * @param array  $args   Arguments.
	 *
	 * @return mixed
	 */
	private function call_private( $instance, $name, array $args = array() ) {
		$method = new \ReflectionMethod( $instance, $name );
		$method->setAccessible( true );

		return $method->invokeArgs( $instance, $args );
	}

	/**
	 * The priorities and callback IDs registered on a hook.
	 *
	 * @param string $hook_name Hook name.
	 *
	 * @return array
	 */
	private function hook_snapshot( $hook_name ) {
		global $wp_filter;

		$snapshot = array();

		if ( ! isset( $wp_filter[ $hook_name ] ) ) {
			return $snapshot;
		}

		foreach ( $wp_filter[ $hook_name ]->callbacks as $priority => $callbacks ) {
			$snapshot[ $priority ] = array_keys( $callbacks );
		}

		return $snapshot;
	}

	/**
	 * Database queries a callable runs with an empty cache, then again with a warm one.
	 *
	 * @param callable $lookup The lookup.
	 *
	 * @return int[] Cold count, warm count.
	 */
	private function cold_and_warm_queries( $lookup ) {
		global $wpdb;

		wp_cache_flush();

		$start = $wpdb->num_queries;
		call_user_func( $lookup );
		$cold = $wpdb->num_queries - $start;

		$start = $wpdb->num_queries;
		call_user_func( $lookup );
		$warm = $wpdb->num_queries - $start;

		return array( $cold, $warm );
	}

	// ---------------------------------------------------------------------
	// Archived, spam and deleted sites: same results as v1.11.0.
	// ---------------------------------------------------------------------

	public function test_lookups_find_support_users_on_archived_spam_and_deleted_sites() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Site statuses exist only on multisite.' );
		}

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );

		try {
			list( $support_user_id, $identifier ) = $this->create_support_user();
			$uninstaller                          = new Uninstaller( $this->config );

			foreach ( array( 'archived', 'spam', 'deleted' ) as $status ) {
				update_blog_status( $blog_id, $status, 1 );

				$this->assertSame( $support_user_id, $this->support_user->exists(), "exists() on a site marked $status" );
				$this->assertSame( array( $support_user_id ), wp_list_pluck( $this->support_user->get_all(), 'ID' ), "get_all() on a site marked $status" );
				$this->assertInstanceOf( 'WP_User', $this->support_user->get( $identifier ), "get() on a site marked $status" );
				$this->assertSame( array( $support_user_id ), $this->call_private( $uninstaller, 'support_user_ids' ), "support_user_ids() on a site marked $status" );

				update_blog_status( $blog_id, $status, 0 );
			}
		} finally {
			restore_current_blog();
		}
	}

	public function test_network_uninstall_deletes_a_support_user_on_an_archived_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Site statuses exist only on multisite.' );
		}

		add_filter( 'pre_http_request', array( $this, 'fail_http_requests' ) );

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		list( $support_user_id ) = $this->create_support_user();
		restore_current_blog();
		update_blog_status( $blog_id, 'archived', 1 );

		$uninstaller = new Uninstaller( $this->config, array( 'network' => true ) );
		$report      = $uninstaller->run();

		clean_user_cache( $support_user_id );

		$this->assertSame( 1, $report['support_users'] );
		$this->assertFalse( get_userdata( $support_user_id ) );
	}

	// ---------------------------------------------------------------------
	// Query counts: the same as get_users() with the v1.11.0 arguments.
	// ---------------------------------------------------------------------

	public function test_lookups_run_as_many_queries_as_get_users() {
		$this->create_member();
		$this->create_member();
		list( , $identifier ) = $this->create_support_user();
		$this->create_support_user();
		$this->create_support_user( false );

		$key          = 'tl_' . self::NS . '_id';
		$support_user = $this->support_user;
		$uninstaller  = new Uninstaller( $this->config );
		$test         = $this;
		$network      = is_multisite() ? array( 'blog_id' => 0 ) : array();

		$cases = array(
			'exists()'                       => array(
				array( 'number' => 1, 'meta_key' => $key, 'meta_value' => '', 'meta_compare' => 'EXISTS', 'fields' => 'ID' ),
				function () use ( $support_user ) {
					$support_user->exists();
				},
			),
			'get()'                          => array(
				array( 'number' => 1, 'meta_key' => $key, 'meta_value' => $identifier ),
				function () use ( $support_user, $identifier ) {
					$support_user->get( $identifier );
				},
			),
			'get_all()'                      => array(
				array( 'number' => -1, 'meta_key' => $key, 'meta_compare' => 'EXISTS', 'meta_value' => '' ),
				function () use ( $support_user ) {
					$support_user->get_all();
				},
			),
			'has_support_users_on_network()' => array(
				array( 'number' => 1, 'fields' => 'ID', 'meta_key' => $key, 'meta_compare' => 'EXISTS' ) + $network,
				function () use ( $test, $support_user ) {
					$test->call_private_public( $support_user, 'has_support_users_on_network' );
				},
			),
			'support_user_ids()'             => array(
				array( 'meta_key' => $key, 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => -1 ),
				function () use ( $test, $uninstaller ) {
					$test->call_private_public( $uninstaller, 'support_user_ids' );
				},
			),
			'support_user_ids( true )'       => array(
				array( 'meta_key' => $key, 'meta_compare' => 'EXISTS', 'fields' => 'ID', 'number' => -1 ) + $network,
				function () use ( $test, $uninstaller ) {
					$test->call_private_public( $uninstaller, 'support_user_ids', array( true ) );
				},
			),
		);

		foreach ( $cases as $label => $case ) {
			$get_users_args = $case[0];

			$expected = $this->cold_and_warm_queries(
				function () use ( $get_users_args ) {
					get_users( $get_users_args );
				}
			);
			$actual   = $this->cold_and_warm_queries( $case[1] );

			$this->assertSame( $expected, $actual, "$label: [cold, warm] query counts differ from get_users()" );
			$this->assertSame( 0, $actual[1], "$label: a repeat call should be served from the cache" );
		}
	}

	/**
	 * Public wrapper so closures can call private methods.
	 *
	 * @param object $instance The object.
	 * @param string $name     Method name.
	 * @param array  $args     Arguments.
	 *
	 * @return mixed
	 */
	public function call_private_public( $instance, $name, array $args = array() ) {
		return $this->call_private( $instance, $name, $args );
	}

	// ---------------------------------------------------------------------
	// Other plugins' hooks.
	// ---------------------------------------------------------------------

	public function test_other_plugins_hooks_still_fire_on_support_user_queries() {
		list( , $identifier ) = $this->create_support_user();

		$fired = array(
			'pre_get_users'  => 0,
			'pre_user_query' => 0,
		);

		$on_pre_get_users  = function () use ( &$fired ) {
			++$fired['pre_get_users'];
		};
		$on_pre_user_query = function () use ( &$fired ) {
			++$fired['pre_user_query'];
		};

		add_action( 'pre_get_users', $on_pre_get_users );
		add_action( 'pre_user_query', $on_pre_user_query );

		$this->support_user->exists();
		$this->support_user->get_all();
		$this->support_user->get( $identifier );

		remove_action( 'pre_get_users', $on_pre_get_users );
		remove_action( 'pre_user_query', $on_pre_user_query );

		$this->assertSame(
			array(
				'pre_get_users'  => 3,
				'pre_user_query' => 3,
			),
			$fired
		);
	}

	public function test_lookups_leave_the_registered_callbacks_unchanged() {
		global $wp_filter;

		list( , $identifier ) = $this->create_support_user();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$before      = $this->hook_snapshot( 'pre_get_users' );
		$uninstaller = new Uninstaller( $this->config );

		$this->support_user->exists();
		$this->support_user->get_all();
		$this->support_user->get( $identifier );
		$this->call_private( $this->support_user, 'has_support_users_on_network' );
		$this->call_private( $uninstaller, 'support_user_ids' );
		$this->call_private( $uninstaller, 'support_user_ids', array( true ) );

		$this->assertSame( $before, $this->hook_snapshot( 'pre_get_users' ) );
		$this->assertFalse( isset( $wp_filter['pre_get_users']->callbacks[ PHP_INT_MAX ] ) );
	}

	public function test_another_plugins_own_query_keeps_its_changes() {
		$this->create_support_user();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->support_user->get_all();

		$other_query = new \WP_User_Query(
			array(
				'number' => 1,
				'fields' => 'ID',
			)
		);

		$this->assertSame( 'last_login', $other_query->get( 'meta_key' ) );
		$this->assertSame( 'meta_value_num', $other_query->get( 'orderby' ) );
	}

	public function test_a_plugin_hooked_at_the_last_priority_is_still_undone() {
		$this->create_member();
		list( $support_user_id, $identifier ) = $this->create_support_user( false );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ), PHP_INT_MAX );

		$this->assertSame( array( $support_user_id ), wp_list_pluck( $this->support_user->get_all(), 'ID' ) );
		$this->assertSame( $support_user_id, $this->support_user->exists() );
		$this->assertInstanceOf( 'WP_User', $this->support_user->get( $identifier ) );
	}

	public function test_a_query_another_plugin_runs_during_the_lookup_keeps_its_arguments() {
		$this->create_support_user();

		$key          = 'tl_' . self::NS . '_id';
		$nested_query = null;

		// A plugin that runs its own user query whenever it sees a support-user lookup.
		$plugin = function ( $query ) use ( $key, &$nested_query ) {
			$is_support_lookup = $key === $query->get( 'meta_key' );

			if ( $is_support_lookup && null === $nested_query ) {
				$nested_query = new \WP_User_Query(
					array(
						'number' => 1,
						'fields' => 'ID',
						'role'   => 'editor',
					)
				);
			}
		};
		add_action( 'pre_get_users', $plugin );

		$this->support_user->get_all();

		remove_action( 'pre_get_users', $plugin );

		$this->assertInstanceOf( 'WP_User_Query', $nested_query, 'the plugin saw the support-user lookup' );
		$this->assertSame( 'editor', $nested_query->get( 'role' ) );
		$this->assertSame( '', $nested_query->get( 'meta_key' ) );
	}

	public function test_lookup_inside_another_plugins_pre_get_users_callback() {
		$this->create_member();
		list( $support_user_id ) = $this->create_support_user( false );

		$support_user = $this->support_user;
		$log          = array();
		$found        = null;
		$is_inside    = false;

		// Priority 10: changes every user query, and looks up support users while doing so.
		$first = function ( $query ) use ( $support_user, &$log, &$found, &$is_inside ) {
			$query->set( 'meta_key', 'last_login' );

			if ( $is_inside ) {
				return;
			}

			$is_inside = true;
			$log[]     = 'first';
			$found     = wp_list_pluck( $support_user->get_all(), 'ID' );
			$is_inside = false;
		};
		// Priority 20 and PHP_INT_MAX: two more plugins that must still run on the outer query.
		$second = function () use ( &$log, &$is_inside ) {
			if ( ! $is_inside ) {
				$log[] = 'second';
			}
		};
		$last   = function ( $query ) use ( &$log, &$is_inside ) {
			$query->set( 'orderby', 'meta_value_num' );

			if ( ! $is_inside ) {
				$log[] = 'last';
			}
		};

		add_action( 'pre_get_users', $first, 10 );
		add_action( 'pre_get_users', $second, 20 );
		add_action( 'pre_get_users', $last, PHP_INT_MAX );

		$before = $this->hook_snapshot( 'pre_get_users' );

		$outer_query = new \WP_User_Query(
			array(
				'number' => 1,
				'fields' => 'ID',
			)
		);

		$after = $this->hook_snapshot( 'pre_get_users' );

		remove_action( 'pre_get_users', $first, 10 );
		remove_action( 'pre_get_users', $second, 20 );
		remove_action( 'pre_get_users', $last, PHP_INT_MAX );

		$this->assertSame( array( $support_user_id ), $found, 'the nested lookup returns only the support user' );
		$this->assertSame( array( 'first', 'second', 'last' ), $log, 'every callback runs once on the outer query, in order' );
		$this->assertSame( 'last_login', $outer_query->get( 'meta_key' ), 'the outer query keeps the first plugin\'s change' );
		$this->assertSame( 'meta_value_num', $outer_query->get( 'orderby' ), 'the outer query keeps the last plugin\'s change' );
		$this->assertSame( $before, $after, 'no callback is added or removed' );
	}

	// ---------------------------------------------------------------------
	// A lookup that returns the wrong users anyway.
	// ---------------------------------------------------------------------

	public function test_get_all_drops_users_without_an_identifier() {
		$member_id               = $this->create_member();
		list( $support_user_id ) = $this->create_support_user();

		// A plugin that answers every user query itself.
		$answer = function () use ( $member_id, $support_user_id ) {
			return array( $member_id, $support_user_id );
		};
		add_filter( 'users_pre_query', $answer );

		$found = wp_list_pluck( $this->support_user->get_all(), 'ID' );

		remove_filter( 'users_pre_query', $answer );

		$this->assertSame( array( $support_user_id ), $found );
	}

	public function test_network_uninstall_deletes_no_member_when_the_lookup_returns_one() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Deleting users who belong to no site runs only on multisite.' );
		}

		$member_id = $this->create_member();
		remove_user_from_blog( $member_id, get_current_blog_id() );

		// A plugin that answers every user query itself.
		$answer = function () use ( $member_id ) {
			return array( $member_id );
		};
		add_filter( 'users_pre_query', $answer );

		$uninstaller = new Uninstaller( $this->config );
		$deleted     = $this->call_private( $uninstaller, 'delete_unclaimed_support_users' );

		remove_filter( 'users_pre_query', $answer );
		clean_user_cache( $member_id );

		$this->assertSame( 0, $deleted );
		$this->assertInstanceOf( 'WP_User', get_userdata( $member_id ) );
	}

	// ---------------------------------------------------------------------
	// has_support_users_on_network().
	// ---------------------------------------------------------------------

	public function test_network_check_is_false_when_only_members_exist() {
		$this->create_member();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->assertFalse( $this->call_private( $this->support_user, 'has_support_users_on_network' ) );
	}

	public function test_network_check_finds_a_support_user_on_another_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		list( $support_user_id ) = $this->create_support_user( false );
		restore_current_blog();

		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$uninstaller = new Uninstaller( $this->config );

		$this->assertTrue( $this->call_private( $this->support_user, 'has_support_users_on_network' ) );
		$this->assertSame( array( $support_user_id ), $this->call_private( $uninstaller, 'support_user_ids', array( true ) ) );

		// Lookups for the current site still leave out a user who belongs only to another site.
		$this->assertFalse( $this->support_user->exists() );
		$this->assertSame( array(), $this->support_user->get_all() );
		$this->assertSame( array(), $this->call_private( $uninstaller, 'support_user_ids' ) );
	}

	// ---------------------------------------------------------------------
	// Cleanup, reference safety and identifier reads.
	// ---------------------------------------------------------------------

	public function test_the_sdk_does_not_call_fill_query_vars() {
		$source = file_get_contents( dirname( __DIR__ ) . '/src/SupportUser.php' );

		$this->assertFalse( strpos( $source, 'fill_query_vars' ), 'The SDK supports WordPress 4.1+ and fill_query_vars() was added in 4.4.' );
	}

	public function test_an_exception_from_another_plugins_callback_leaves_no_callbacks_registered() {
		global $wp_filter;

		$saved_hook  = isset( $wp_filter['pre_get_users'] ) ? clone $wp_filter['pre_get_users'] : null;
		$saved_stack = $GLOBALS['wp_current_filter'];
		$thrower     = function () {
			throw new \RuntimeException( 'Expected callback failure' );
		};
		add_action( 'pre_get_users', $thrower );
		$before = $this->hook_snapshot( 'pre_get_users' );

		try {
			$thrown = 0;

			for ( $i = 0; $i < 3; ++$i ) {
				try {
					$this->support_user->get_all();
				} catch ( \RuntimeException $expected ) {
					++$thrown;
				}
			}

			$after = $this->hook_snapshot( 'pre_get_users' );
		} finally {
			if ( null === $saved_hook ) {
				unset( $wp_filter['pre_get_users'] );
			} else {
				$wp_filter['pre_get_users'] = $saved_hook;
			}
			$GLOBALS['wp_current_filter'] = $saved_stack;
		}

		$this->assertSame( 3, $thrown, 'the exception reaches the caller' );
		$this->assertSame( $before, $after, 'no temporary callback stays registered' );
	}

	public function test_a_query_template_another_plugin_shares_is_left_alone() {
		$this->create_support_user();

		$defaults = array(
			'fields'  => 'ID',
			'number'  => 1,
			'orderby' => 'display_name',
			'order'   => 'DESC',
		);
		$template = $defaults;
		$plugin   = function ( $query ) use ( &$template ) {
			$query->query_vars =& $template;
		};
		add_action( 'pre_get_users', $plugin );

		try {
			$found = $this->support_user->exists();
			$after = array_intersect_key( $template, $defaults );
		} finally {
			remove_action( 'pre_get_users', $plugin );
		}

		$this->assertNotFalse( $found, 'the lookup still finds the support user' );
		$this->assertSame( $defaults, $after, 'the shared array keeps its own values' );
	}

	public function test_get_all_reads_the_same_identifier_key_the_query_matched() {
		$key = 'tl_' . self::NS . '_id';
		list( $support_user_id, $identifier ) = $this->create_support_user( false );

		// A site-prefixed option with the same name, empty, is read first by get_user_option().
		update_user_option( $support_user_id, $key, '', false );

		$this->assertSame( $identifier, get_user_meta( $support_user_id, $key, true ) );
		$this->assertSame( array( $support_user_id ), wp_list_pluck( $this->support_user->get_all(), 'ID' ) );
	}

	public function test_network_uninstall_reads_the_same_identifier_key_the_query_matched() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Deleting users who belong to no site runs only on multisite.' );
		}

		$key = 'tl_' . self::NS . '_id';
		list( $support_user_id ) = $this->create_support_user( false );
		update_user_option( $support_user_id, $key, '', false );
		remove_user_from_blog( $support_user_id, get_current_blog_id() );

		$uninstaller = new Uninstaller( $this->config );
		$deleted     = $this->call_private( $uninstaller, 'delete_unclaimed_support_users' );

		clean_user_cache( $support_user_id );

		$this->assertSame( 1, $deleted );
		$this->assertFalse( get_userdata( $support_user_id ) );
	}
}
