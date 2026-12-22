<?php
/**
 * Support-user lookups keep their identifier arguments when other plugins change user queries.
 *
 * Plugins that hook `pre_get_users` can replace arguments such as `meta_key`. These tests cover
 * that the lookups still match only users who hold the identifier, run the same queries as
 * get_users(), remove their temporary callbacks (also when another callback throws), leave
 * arrays that other plugins share untouched, and read the identifier from the key the query matched.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use TrustedLogin\Tests\Helpers\LogCaptureTrait;
use WP_UnitTestCase;

require_once __DIR__ . '/Helpers/LogCaptureTrait.php';

class SupportUserQueryFiltersTest extends WP_UnitTestCase {

	use LogCaptureTrait;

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
		remove_action( 'pre_user_query', array( $this, 'match_every_user' ) );
		remove_filter( 'pre_http_request', array( $this, 'fail_http_requests' ) );
		remove_filter( 'query', array( $this, 'skip_user_deletes' ) );
		$this->stop_log_capture();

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
	 * Creates an ordinary site member and an administrator.
	 *
	 * @return int[] User IDs.
	 */
	private function create_member_and_admin() {
		return array( $this->create_member(), self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Creates a user with a registration date in the future, so queries that sort by it list the user first.
	 *
	 * @param string $role    Role name.
	 * @param int    $seconds Seconds from now.
	 *
	 * @return int User ID.
	 */
	private function create_user_registered_in( $role, $seconds ) {
		return self::factory()->user->create( array( 'role' => $role, 'user_registered' => gmdate( 'Y-m-d H:i:s', time() + $seconds ) ) );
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

		$this->assertSame( array( $support_user_id ), $this->call_private( $uninstaller, 'support_user_ids' ) );
		$this->assertSame( array( $support_user_id ), $this->call_private( $uninstaller, 'support_user_ids', array( true ) ) );
	}

	public function test_network_uninstall_deletes_no_member_when_a_plugin_replaces_the_meta_key() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Deleting users who belong to no site runs only on multisite.' );
		}

		$member_id = $this->create_member();
		remove_user_from_blog( $member_id, get_current_blog_id() );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$uninstaller = new Uninstaller( $this->config );

		$this->assertSame( 0, $this->call_private( $uninstaller, 'delete_unclaimed_support_users' ) );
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
	// The cloned role stays while a user holds it.
	// ---------------------------------------------------------------------

	/**
	 * Creates the cloned support role and a user who holds it, with no
	 * identifier meta and no recorded login.
	 *
	 * @return string The cloned role name.
	 */
	private function create_cloned_role_holder() {
		$role = ( new SupportRole( $this->config, new Logging( $this->config ) ) )->get();

		$this->assertInstanceOf( \WP_Role::class, $role, 'fixture: the cloned role must exist' );

		self::factory()->user->create( array( 'role' => $role->name ) );

		return $role->name;
	}

	public function test_the_cloned_role_counts_a_holder_the_plugin_has_not_seen_log_in() {
		$role_name = $this->create_cloned_role_holder();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$has_holders = $this->call_private( $this->support_user, 'cloned_role_has_users' );

		remove_role( $role_name );

		$this->assertTrue( $has_holders );
	}

	public function test_delete_keeps_the_cloned_role_held_by_a_user_the_plugin_has_not_seen_log_in() {
		add_filter( 'pre_http_request', array( $this, 'fail_http_requests' ) );

		$role_name = $this->create_cloned_role_holder();
		list( $support_user_id, $identifier ) = $this->create_support_user();
		wp_update_user( array( 'ID' => $support_user_id, 'role' => $role_name ) );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->support_user->delete( $identifier );

		$role_kept = null !== get_role( $role_name );

		remove_role( $role_name );

		$this->assertTrue( $role_kept, 'the role held by another user must stay' );
	}

	// ---------------------------------------------------------------------
	// Query counts: the same as a get_users() call that returns the users and their meta.
	// ---------------------------------------------------------------------

	public function test_lookups_run_as_many_queries_as_get_users() {
		$this->create_member();
		$this->create_member();
		list( , $identifier ) = $this->create_support_user();
		$this->create_support_user();
		$this->create_support_user( false );

		$role_name    = ( new SupportRole( $this->config, new Logging( $this->config ) ) )->get()->name;
		$key          = 'tl_' . self::NS . '_id';
		$support_user = $this->support_user;
		$uninstaller  = new Uninstaller( $this->config );
		$network      = is_multisite() ? array( 'blog_id' => 0 ) : array();

		$cases = array(
			'exists()'                       => array(
				array( 'number' => 0, 'meta_key' => $key, 'meta_value' => '', 'meta_compare' => 'EXISTS' ),
				function () use ( $support_user ) {
					$support_user->exists();
				},
			),
			'get()'                          => array(
				array( 'number' => 0, 'meta_key' => $key, 'meta_compare' => 'EXISTS', 'meta_value' => '' ),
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
			'cloned_role_has_users()'        => array(
				array( 'role' => $role_name ),
				function () use ( $support_user ) {
					$this->call_private( $support_user, 'cloned_role_has_users' );
				},
			),
			'support_user_ids()'             => array(
				array( 'meta_key' => $key, 'meta_compare' => 'EXISTS', 'meta_value' => '', 'number' => 0 ),
				function () use ( $uninstaller ) {
					$this->call_private( $uninstaller, 'support_user_ids' );
				},
			),
			'support_user_ids( true )'       => array(
				array( 'meta_key' => $key, 'meta_compare' => 'EXISTS', 'meta_value' => '', 'number' => 0 ) + $network,
				function () use ( $uninstaller ) {
					$this->call_private( $uninstaller, 'support_user_ids', array( true ) );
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
		$this->support_user->get_ids( true );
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

	/**
	 * What a user-search plugin does when it rewrites the SQL of every user query to match everyone.
	 *
	 * @param \WP_User_Query $query The query about to run.
	 */
	public function match_every_user( $query ) {
		global $wpdb;

		$query->query_from  = "FROM {$wpdb->users}";
		$query->query_where = 'WHERE 1=1';
	}

	public function test_get_returns_only_the_holder_of_the_identifier_when_a_plugin_widens_the_sql() {
		$this->create_member();
		list( $support_user_id, $identifier ) = $this->create_support_user();
		$this->create_support_user();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$found     = $this->support_user->get( $identifier );
		$not_found = $this->support_user->get( md5( 'not-an-identifier' ) );

		$this->assertInstanceOf( 'WP_User', $found );
		$this->assertSame( $support_user_id, $found->ID );
		$this->assertNull( $not_found );
	}

	public function test_lookups_work_when_a_plugin_changes_the_returned_fields_last() {
		list( $support_user_id, $identifier ) = $this->create_support_user();

		foreach ( array( 'ID', 'all', 'user_login', array( 'ID', 'user_login' ) ) as $fields ) {
			$change_fields = function ( $query ) use ( $fields ) {
				$query->query_vars['fields'] = $fields;
			};
			$add_last      = function () use ( $change_fields ) {
				add_action( 'pre_get_users', $change_fields, PHP_INT_MAX );
			};
			add_action( 'pre_get_users', $add_last );

			$ids = $this->support_user->get_ids();
			remove_action( 'pre_get_users', $change_fields, PHP_INT_MAX );
			$found = $this->support_user->get( $identifier );
			remove_action( 'pre_get_users', $change_fields, PHP_INT_MAX );
			$all = $this->support_user->get_all();

			remove_action( 'pre_get_users', $change_fields, PHP_INT_MAX );
			remove_action( 'pre_get_users', $add_last );

			$label = wp_json_encode( $fields );
			$this->assertSame( array( $support_user_id ), $ids, $label );
			$this->assertSame( $support_user_id, $found->ID, $label );
			$this->assertSame( array( $support_user_id ), wp_list_pluck( $all, 'ID' ), $label );
		}
	}

	public function test_delete_keeps_the_support_users_posts_when_no_admin_has_the_plugins_meta() {
		$admin_id                             = $this->create_user_registered_in( 'administrator', HOUR_IN_SECONDS );
		list( $support_user_id, $identifier ) = $this->create_support_user();
		$post_id                              = self::factory()->post->create( array( 'post_author' => $support_user_id ) );
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->support_user->delete( $identifier );

		$this->assert_post_given_to( $admin_id, $post_id );
	}

	/**
	 * A support user whose role is administrator, newer than every other admin.
	 *
	 * @return array{0: int, 1: string, 2: int} User ID, identifier hash and the ID of a published post.
	 */
	private function create_newest_admin_support_user() {
		list( $support_user_id, $identifier ) = $this->create_support_user();

		wp_update_user( array( 'ID' => $support_user_id, 'role' => 'administrator', 'user_registered' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) );

		return array( $support_user_id, $identifier, self::factory()->post->create( array( 'post_author' => $support_user_id ) ) );
	}

	public function test_delete_gives_posts_to_another_admin_when_the_support_user_is_the_newest_admin() {
		$admin_id                        = $this->create_user_registered_in( 'administrator', HOUR_IN_SECONDS );
		list( , $identifier, $post_id ) = $this->create_newest_admin_support_user();

		$this->support_user->delete( $identifier );

		$this->assert_post_given_to( $admin_id, $post_id );
	}

	public function test_delete_gives_posts_to_an_admin_when_a_plugin_widens_the_sql() {
		$admin_id                                        = $this->create_user_registered_in( 'administrator', HOUR_IN_SECONDS );
		list( $support_user_id, $identifier, $post_id ) = $this->create_newest_admin_support_user();
		$this->create_user_registered_in( 'subscriber', WEEK_IN_SECONDS );
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$this->support_user->delete( $identifier );

		$this->assertFalse( get_userdata( $support_user_id ) );
		$this->assert_post_given_to( $admin_id, $post_id );
	}

	public function test_uninstall_deletes_by_id_and_gives_posts_to_another_admin() {
		$admin_id                              = $this->create_user_registered_in( 'administrator', HOUR_IN_SECONDS );
		list( $support_user_id, , $post_id ) = $this->create_newest_admin_support_user();
		$change_fields                         = function ( $query ) {
			$query->set( 'fields', array( 'ID' ) );
		};
		add_action( 'pre_get_users', $change_fields );

		$this->call_private( new Uninstaller( $this->config ), 'delete_support_user', array( $this->support_user, $support_user_id ) );

		remove_action( 'pre_get_users', $change_fields );

		$this->assertFalse( get_userdata( $support_user_id ) );
		$this->assert_post_given_to( $admin_id, $post_id );
	}

	public function test_get_ids_returns_only_holders_when_a_plugin_widens_the_sql() {
		$this->create_member();
		list( $support_user_id ) = $this->create_support_user();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$this->assertSame( array( $support_user_id ), $this->support_user->get_ids() );
		$this->assertSame( array( $support_user_id ), $this->support_user->get_ids( true ) );
	}

	public function test_exists_returns_only_a_support_user_when_a_plugin_widens_the_sql() {
		$this->create_member();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$this->assertFalse( $this->support_user->exists(), 'no support user yet' );

		list( $support_user_id ) = $this->create_support_user();

		$this->assertSame( $support_user_id, $this->support_user->exists() );
	}

	public function test_a_support_user_can_be_created_when_a_plugin_widens_the_sql() {
		$this->create_member();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$user_id = $this->support_user->create();

		remove_role( $this->support_user->role->get_name() );

		$this->assertIsInt( $user_id );
	}

	public function test_delete_removes_the_role_and_endpoint_when_a_plugin_widens_the_sql() {
		$this->create_member();
		$role_name                            = $this->support_user->role->get()->name;
		list( $support_user_id, $identifier ) = $this->create_support_user();
		wp_update_user( array( 'ID' => $support_user_id, 'role' => $role_name ) );

		$endpoint = new Endpoint( $this->config, new Logging( $this->config ) );
		$endpoint->update( 'endpoint-value' );
		$this->assertSame( 'endpoint-value', $endpoint->get(), 'fixture: the endpoint is stored' );

		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$this->support_user->delete( $identifier );

		$role_kept     = null !== get_role( $role_name );
		$endpoint_kept = '' !== (string) $endpoint->get();

		remove_role( $role_name );
		$endpoint->delete();

		$this->assertFalse( $role_kept, 'no user holds the cloned role' );
		$this->assertFalse( $endpoint_kept, 'no support user is left' );
	}

	public function test_delete_keeps_the_cloned_role_another_user_holds_when_a_plugin_widens_the_sql() {
		$this->create_member();
		$role_name            = $this->create_cloned_role_holder();
		list( , $identifier ) = $this->create_support_user();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$this->support_user->delete( $identifier );

		$role_kept = null !== get_role( $role_name );

		remove_role( $role_name );

		$this->assertTrue( $role_kept );
	}

	public function test_lookups_leave_out_another_sites_support_user_when_a_plugin_widens_the_sql() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		switch_to_blog( self::factory()->blog->create() );
		list( $support_user_id, $identifier ) = $this->create_support_user();
		restore_current_blog();

		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$this->assertNull( $this->support_user->get( $identifier ) );
		$this->assertFalse( $this->support_user->exists() );
		$this->assertSame( array(), $this->support_user->get_ids() );
		$this->assertSame( array(), $this->support_user->get_all() );
		$this->assertSame( array( $support_user_id ), $this->support_user->get_ids( true ) );
	}

	public function test_this_sites_support_user_is_found_when_another_sites_is_listed_before_it() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		switch_to_blog( self::factory()->blog->create() );
		list( $other_site_user_id ) = $this->create_support_user();
		restore_current_blog();
		list( $user_id, $identifier ) = $this->create_support_user();

		// A plugin that answers every user query itself, in its own order.
		$answer = function () use ( $other_site_user_id, $user_id ) {
			return array( $other_site_user_id, $user_id );
		};
		add_filter( 'users_pre_query', $answer );

		$ids   = $this->support_user->get_ids();
		$found = $this->support_user->get( $identifier );

		remove_filter( 'users_pre_query', $answer );

		$this->assertSame( array( $user_id ), $ids );
		$this->assertInstanceOf( \WP_User::class, $found );
		$this->assertSame( $user_id, $found->ID );
	}

	public function test_a_support_user_kept_for_another_site_is_not_found_here_after_delete() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		list( $support_user_id, $identifier ) = $this->create_support_user();
		$other_blog_id                        = self::factory()->blog->create();
		update_user_option( $support_user_id, 'tl_' . self::NS . '_expires', time() + HOUR_IN_SECONDS );
		add_user_to_blog( $other_blog_id, $support_user_id, 'editor' );
		switch_to_blog( $other_blog_id );
		update_user_option( $support_user_id, 'tl_' . self::NS . '_expires', time() + HOUR_IN_SECONDS );
		restore_current_blog();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$deleted = $this->support_user->delete( $identifier );
		$found   = $this->support_user->get( $identifier );

		$this->assertTrue( $deleted );
		$this->assertNull( $found );
		$this->assertTrue( is_user_member_of_blog( $support_user_id, $other_blog_id ) );
	}

	public function test_a_member_of_another_site_keeps_no_grant_data_of_this_site_after_delete() {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		list( $support_user_id, $identifier ) = $this->create_support_user();
		$other_blog_id                        = self::factory()->blog->create();
		add_user_to_blog( $other_blog_id, $support_user_id, 'editor' );
		$grant = array(
			'site' => get_site_url(),
			'id'   => md5( 'the grant on this site' ),
		);
		update_user_option( $support_user_id, 'tl_' . self::NS . '_site_hash', str_repeat( 'b', 32 ), true );
		update_user_option( $support_user_id, 'tl_' . self::NS . '_expires', time() + HOUR_IN_SECONDS );
		update_user_option( $support_user_id, 'tl_' . self::NS . '_revoke_id', $grant );
		update_user_option( $support_user_id, 'tl_' . self::NS . '_created_by', 1 );
		$meta_rows = "SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s";
		$of_grant  = '%' . $wpdb->esc_like( 'tl_' . self::NS . '_' ) . '%';
		$this->assertSame( '5', (string) $wpdb->get_var( $wpdb->prepare( $meta_rows, $support_user_id, $of_grant ) ), 'fixture: the grant has five meta rows' );

		$deleted = $this->support_user->delete( $identifier );

		$this->assertTrue( $deleted );
		$this->assertTrue( is_user_member_of_blog( $support_user_id, $other_blog_id ), 'fixture: the user stays on the network' );
		$this->assertSame( '0', (string) $wpdb->get_var( $wpdb->prepare( $meta_rows, $support_user_id, $of_grant ) ) );
	}

	public function test_delete_runs_the_same_number_of_queries_however_many_members_there_are() {
		global $wpdb;

		$counts = array();

		self::factory()->user->create( array( 'role' => 'administrator' ) );
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		foreach ( array( 1, 10 ) as $members ) {
			self::factory()->user->create_many( $members, array( 'role' => 'subscriber', 'user_registered' => gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS ) ) );
			list( , $identifier ) = $this->create_support_user();
			wp_cache_flush();

			$start = $wpdb->num_queries;
			$this->support_user->delete( $identifier );
			$counts[] = $wpdb->num_queries - $start;
		}

		$this->assertSame( $counts[0], $counts[1] );
	}

	public function test_delete_removes_only_the_support_user_when_a_plugin_widens_the_sql() {
		$member_ids                           = $this->create_member_and_admin();
		list( $support_user_id, $identifier ) = $this->create_support_user();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$deleted = $this->support_user->delete( $identifier );

		$this->assertTrue( $deleted );
		$this->assertFalse( get_userdata( $support_user_id ), 'the support user is removed' );
		$this->assert_members_of_this_site( $member_ids );
	}

	public function test_delete_removes_nobody_when_no_user_holds_the_identifier() {
		$member_ids = $this->create_member_and_admin();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$deleted = $this->support_user->delete( md5( 'not-an-identifier' ) );

		$this->assertFalse( $deleted );
		$this->assert_members_of_this_site( $member_ids );
	}

	public function test_login_after_expiry_removes_only_the_support_user_when_a_plugin_widens_the_sql() {
		$member_ids                           = $this->create_member_and_admin();
		list( $support_user_id, $identifier ) = $this->create_support_user();
		update_user_option( $support_user_id, 'tl_' . self::NS . '_expires', time() - HOUR_IN_SECONDS );
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$result = $this->support_user->maybe_login( $identifier );

		$this->assertWPError( $result );
		$this->assertSame( 'access_expired', $result->get_error_code() );
		$this->assertFalse( get_userdata( $support_user_id ), 'the expired support user is removed' );
		$this->assert_members_of_this_site( $member_ids );
	}

	public function test_login_signs_in_the_support_user_when_a_plugin_widens_the_sql() {
		$member_ids                           = $this->create_member_and_admin();
		list( $support_user_id, $identifier ) = $this->create_support_user();
		update_user_option( $support_user_id, 'tl_' . self::NS . '_expires', time() + HOUR_IN_SECONDS );
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );
		add_filter( 'send_auth_cookies', '__return_false' );

		$result = $this->support_user->maybe_login( $identifier );

		$this->assertTrue( $result );
		$this->assertSame( $support_user_id, get_current_user_id() );
		$this->assert_members_of_this_site( $member_ids );
	}

	/**
	 * Models a database that refuses to delete users and their meta.
	 *
	 * @param string $sql The SQL about to run.
	 *
	 * @return string
	 */
	public function skip_user_deletes( $sql ) {
		global $wpdb;

		$is_user_delete = preg_match( "/^\\s*DELETE FROM `?({$wpdb->users}|{$wpdb->usermeta})`?\\s/i", $sql );

		return $is_user_delete ? 'SELECT 1' : $sql;
	}

	public function test_delete_stops_when_the_support_user_cannot_be_deleted() {
		list( $support_user_id, $identifier ) = $this->create_support_user();
		add_filter( 'query', array( $this, 'skip_user_deletes' ) );

		$lookups = 0;
		$count   = function () use ( &$lookups ) {
			++$lookups;

			if ( $lookups > 50 ) {
				throw new \RuntimeException( 'delete() keeps looking up the same user' );
			}
		};
		add_action( 'pre_user_query', $count );

		try {
			$result = $this->support_user->delete( $identifier );
			$report = Client::uninstall( $this->config, array( 'network' => false ) );
		} finally {
			remove_action( 'pre_user_query', $count );
			remove_filter( 'query', array( $this, 'skip_user_deletes' ) );
			clean_user_cache( $support_user_id );
		}

		$this->assertInstanceOf( 'WP_User', get_userdata( $support_user_id ), 'fixture: the deletion failed' );
		$this->assertWPError( $result );
		$this->assertSame( 'support_user_not_deleted', $result->get_error_code() );
		$this->assertSame( 0, $report['support_users'] );
	}

	/**
	 * @dataProvider data_user_deletions
	 *
	 * @param bool $is_deleted Whether WordPress deletes the support user.
	 */
	public function test_revoking_everyone_reports_whether_everyone_was_removed( $is_deleted ) {
		list( $support_user_id ) = $this->create_support_user();
		$admin_id                = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );

		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}

		$logging  = new Logging( $this->config );
		$cron     = new Cron( $this->config, $logging );
		$endpoint = new Endpoint( $this->config, $logging );
		$client   = new Client( $this->config, false );
		$fired    = did_action( 'trustedlogin/' . self::NS . '/admin/access_revoked' );
		$cron->init();
		add_filter( 'pre_http_request', array( $this, 'fail_http_requests' ) );

		$_GET[ Endpoint::REVOKE_SUPPORT_QUERY_PARAM ] = self::NS;
		$_GET['_wpnonce']                             = wp_create_nonce( Endpoint::REVOKE_SUPPORT_QUERY_PARAM . '|all' );

		if ( ! $is_deleted ) {
			add_filter( 'query', array( $this, 'skip_user_deletes' ) );
		}

		try {
			$endpoint->maybe_revoke_support();
			$result = $client->revoke_access( 'all' );
		} finally {
			unset( $_GET[ Endpoint::REVOKE_SUPPORT_QUERY_PARAM ], $_GET['_wpnonce'] );
			remove_filter( 'query', array( $this, 'skip_user_deletes' ) );
			clean_user_cache( $support_user_id );
		}

		$this->assertSame( $is_deleted, false === get_userdata( $support_user_id ) );
		$this->assertSame( $is_deleted, true === $result );
		$this->assertSame( $fired + (int) $is_deleted, did_action( 'trustedlogin/' . self::NS . '/admin/access_revoked' ) );
	}

	public function data_user_deletions() {
		return array(
			'deleted'     => array( true ),
			'not deleted' => array( false ),
		);
	}

	public function test_uninstall_on_one_site_leaves_another_sites_support_user_when_a_plugin_widens_the_sql() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		list( $support_user_id ) = $this->create_support_user();
		update_user_option( $support_user_id, 'tl_' . self::NS . '_site_hash', str_repeat( 'b', 32 ), true );
		restore_current_blog();
		add_action( 'pre_user_query', array( $this, 'match_every_user' ) );

		$report = Client::uninstall( $this->config, array( 'network' => false ) );

		$this->assertSame( 0, $report['support_users'] );
		$this->assertSame( array(), $report['saas_revokes_failed'], 'no revoke is attempted for the other site' );
		$this->assertTrue( is_user_member_of_blog( $support_user_id, $blog_id ) );
	}

	public function test_uninstall_preserves_a_local_member_with_a_grant_only_on_another_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		$member_id = $this->create_member();
		$post_id   = self::factory()->post->create( array( 'post_author' => $member_id ) );
		$other_id  = self::factory()->blog->create();
		add_user_to_blog( $other_id, $member_id, 'editor' );
		switch_to_blog( $other_id );
		update_user_option( $member_id, 'tl_' . self::NS . '_id', md5( wp_generate_uuid4() ), true );
		update_user_option( $member_id, 'tl_' . self::NS . '_expires', time() + DAY_IN_SECONDS );
		$this->assertSame( array( $member_id ), $this->support_user->get_ids() );
		restore_current_blog();

		$report = Client::uninstall( $this->config, array( 'network' => false ) );

		$this->assertTrue( is_user_member_of_blog( $member_id, get_current_blog_id() ) );
		$this->assertSame( $member_id, (int) get_post_field( 'post_author', $post_id ) );
		$this->assertSame( 0, $report['support_users'] );
		$this->assertSame( array( $member_id ), $this->support_user->get_ids( true ) );
	}

	public function test_legacy_grant_with_a_local_creator_can_be_revoked_without_a_timer() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}
		list( $id, $identifier ) = $this->create_support_user();
		update_user_option( $id, 'tl_' . self::NS . '_created_by', self::factory()->user->create() );
		$other = self::factory()->blog->create();
		add_user_to_blog( $other, $id, 'editor' );
		switch_to_blog( $other );
		update_user_option( $id, 'tl_' . self::NS . '_expires', time() + DAY_IN_SECONDS );
		restore_current_blog();
		$this->assertSame( array( $id ), $this->support_user->get_ids() );
		$this->assertSame( $id, $this->support_user->get( $identifier )->ID );
		$client = new Client( $this->config, false );
		$this->assertTrue( $client->revoke_access( 'all' ) );
		$this->assertFalse( is_user_member_of_blog( $id, get_current_blog_id() ) );
		$this->assertTrue( is_user_member_of_blog( $id, $other ) );
	}

	public function test_scheduled_removal_respects_an_extended_grant() {
		list( $user_id, $identifier ) = $this->create_support_user();
		update_user_option( $user_id, 'tl_' . self::NS . '_expires', time() + DAY_IN_SECONDS );
		$cron = new Cron( $this->config, new Logging( $this->config ) );
		add_filter( 'wp_doing_cron', '__return_true' );
		try {
			$this->start_log_capture( self::NS );
			$cron->init();
			$hook = 'trustedlogin/' . self::NS . '/access/revoke';
			do_action( $hook, $identifier, 'expiry' );
			$this->assertLogContains( 'The grant is still active', 'notice' );
			$this->assertSame( array( $user_id ), $this->support_user->get_ids() );
			do_action( $hook, $identifier );
			$this->assertFalse( get_userdata( $user_id ), 'a scheduled integration can explicitly revoke an active grant' );
		} finally {
			remove_filter( 'wp_doing_cron', '__return_true' );
		}

		list( $user_id, $identifier ) = $this->create_support_user();
		update_user_option( $user_id, 'tl_' . self::NS . '_expires', time() + DAY_IN_SECONDS );
		$cron->revoke( $identifier );
		$this->assertFalse( get_userdata( $user_id ), 'explicit revocation takes effect immediately' );
	}

	public function test_failed_membership_removal_keeps_the_grant_for_retry() {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		list( $user_id, $identifier ) = $this->create_support_user();
		$expires                      = time() - HOUR_IN_SECONDS;
		update_user_option( $user_id, 'tl_' . self::NS . '_expires', $expires );
		$capabilities = $wpdb->get_blog_prefix() . 'capabilities';
		$keep_membership = function ( $check, $id, $key ) use ( $user_id, $capabilities ) {
			return $user_id === $id && $key === $capabilities ? false : $check;
		};
		add_filter( 'delete_user_metadata', $keep_membership, 10, 3 );
		try {
			$result = $this->support_user->delete( $identifier );
		} finally {
			remove_filter( 'delete_user_metadata', $keep_membership );
		}

		$this->assertTrue( is_user_member_of_blog( $user_id, get_current_blog_id() ) );
		$this->assertWPError( $result );
		$this->assertSame( $expires, (int) get_user_option( 'tl_' . self::NS . '_expires', $user_id ) );
		$this->assertSame( array( $user_id ), $this->support_user->get_ids() );
	}

	public function test_a_removed_grant_needs_no_remote_verification() {
		$requests = 0;
		add_filter(
			'pre_http_request',
			function () use ( &$requests ) {
				++$requests;
				return new \WP_Error( 'offline', 'offline' );
			}
		);
		$checks = new SecurityChecks( $this->config, new Logging( $this->config ) );
		$result = $checks->verify( md5( 'removed-grant' ) );
		$this->assertWPError( $result );
		$this->assertSame( 0, $requests );
		$this->assertSame( 'user_not_found', $result->get_error_code() );
	}

	public function test_a_failed_lookup_is_logged() {
		global $wpdb;

		$this->create_support_user();

		$break = function ( $query ) {
			$query->query_orderby = 'ORDER BY missing_column';
		};

		$this->start_log_capture( self::NS );
		$this->support_user->get_ids();
		$this->assertLogCount( 'The user query failed', 0 );

		$suppress = $wpdb->suppress_errors( true );
		add_action( 'pre_user_query', $break );

		try {
			$this->assertSame( array(), $this->support_user->get_ids() );
		} finally {
			remove_action( 'pre_user_query', $break );
			$wpdb->suppress_errors( $suppress );
		}

		$this->assertLogCount( 'The user query failed', 1 );
		$this->assertLogContains( 'missing_column', 'warning' );

		// The first lookup's result is cached, and the failed query's error is still the last one.
		$this->support_user->get_ids();
		$this->assertLogCount( 'The user query failed', 1 );
	}

	/**
	 * Asserts that a post is still published and has a new author.
	 *
	 * @param int $user_id The new author.
	 * @param int $post_id The post.
	 */
	private function assert_post_given_to( $user_id, $post_id ) {
		$post = get_post( $post_id );

		$this->assertSame( 'publish', $post->post_status );
		$this->assertSame( $user_id, (int) $post->post_author );
	}

	/**
	 * Asserts that each user still exists and still belongs to the current site.
	 *
	 * @param int[] $user_ids User IDs.
	 */
	private function assert_members_of_this_site( $user_ids ) {
		foreach ( $user_ids as $user_id ) {
			$this->assertInstanceOf( 'WP_User', get_userdata( $user_id ), "user $user_id still exists" );
			$this->assertTrue( is_user_member_of_blog( $user_id ), "user $user_id still belongs to the site" );
		}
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
	// Lookups across the network.
	// ---------------------------------------------------------------------

	public function test_network_lookup_is_empty_when_only_members_exist() {
		$this->create_member();
		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$this->assertSame( array(), $this->support_user->get_ids( true ) );
	}

	public function test_network_lookup_finds_a_support_user_on_another_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		$blog_id = self::factory()->blog->create();
		switch_to_blog( $blog_id );
		list( $support_user_id ) = $this->create_support_user( false );
		restore_current_blog();

		add_action( 'pre_get_users', array( $this, 'sort_users_by_last_login' ) );

		$uninstaller = new Uninstaller( $this->config );

		$this->assertSame( array( $support_user_id ), $this->support_user->get_ids( true ) );
		$this->assertSame( array( $support_user_id ), $this->call_private( $uninstaller, 'support_user_ids', array( true ) ) );

		// Lookups for the current site still leave out a user who belongs only to another site.
		$this->assertFalse( $this->support_user->exists() );
		$this->assertSame( array(), $this->support_user->get_all() );
		$this->assertSame( array(), $this->call_private( $uninstaller, 'support_user_ids' ) );
	}

	// ---------------------------------------------------------------------
	// Cleanup, reference safety and identifier reads.
	// ---------------------------------------------------------------------

	public function data_callback_failures() {
		return array(
			'exception' => array( new \RuntimeException( 'Expected callback failure' ) ),
			'error'     => array( new \Error( 'Expected callback failure' ) ),
		);
	}

	/**
	 * @dataProvider data_callback_failures
	 *
	 * @param \Throwable $failure What the other plugin's callback throws.
	 */
	public function test_a_failure_in_another_plugins_callback_leaves_no_callbacks_registered( $failure ) {
		global $wp_filter;

		$saved_hook  = isset( $wp_filter['pre_get_users'] ) ? clone $wp_filter['pre_get_users'] : null;
		$saved_stack = $GLOBALS['wp_current_filter'];
		$thrower     = function () use ( $failure ) {
			throw $failure;
		};
		add_action( 'pre_get_users', $thrower );
		$before = $this->hook_snapshot( 'pre_get_users' );

		try {
			$thrown = 0;

			for ( $i = 0; $i < 3; ++$i ) {
				try {
					$this->support_user->get_all();
				} catch ( \Throwable $expected ) {
					$this->assertSame( $failure, $expected );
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

		$this->assertSame( 3, $thrown, 'the failure reaches the caller' );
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
}
