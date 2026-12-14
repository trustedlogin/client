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
}
