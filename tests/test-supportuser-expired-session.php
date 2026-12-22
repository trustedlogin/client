<?php
/**
 * A logged-in support user is logged out when their access expires.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use TrustedLogin\Tests\Helpers\SupportUserFixtureTrait;
use WP_UnitTestCase;

require_once __DIR__ . '/Helpers/SupportUserFixtureTrait.php';

class SupportUserExpiredSessionTest extends WP_UnitTestCase {

	use SupportUserFixtureTrait;

	const NS = 'expired-session-vendor';

	/**
	 * @var Config
	 */
	private $config;

	/**
	 * @var Cron
	 */
	private $cron;

	public function setUp(): void {
		parent::setUp();

		$this->config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array( 'api_key' => '0123456789abcdef' ),
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => self::NS,
					'email'       => 'support@example.test',
					'website'     => 'https://example.test',
					'support_url' => 'https://example.test/support/',
				),
			)
		);

		$this->cron = new Cron( $this->config, new Logging( $this->config ) );
	}

	/**
	 * Creates a support user.
	 *
	 * @param int $expires_in Seconds until access expires.
	 *
	 * @return int User ID.
	 */
	private function create_support_user( $expires_in ) {
		list( $user_id ) = $this->seed_support_user( self::NS, time() + $expires_in );

		return $user_id;
	}

	/**
	 * The user WordPress finds for a request that carries a user's login cookie.
	 *
	 * @param int $user_id The user whose cookie the request carries.
	 *
	 * @return int User ID, or 0 for a logged-out visitor.
	 */
	private function user_found_for_cookie( $user_id ) {
		$expiration = time() + DAY_IN_SECONDS;
		$token      = \WP_Session_Tokens::get_instance( $user_id )->create( $expiration );

		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $user_id, $expiration, 'logged_in', $token );
		$GLOBALS['current_user']     = null;

		try {
			return get_current_user_id();
		} finally {
			unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		}
	}

	public function test_a_support_user_is_logged_out_and_removed_after_expiry() {
		$user_id = $this->create_support_user( -1 );

		$this->assertSame( $user_id, $this->user_found_for_cookie( $user_id ), 'fixture: the login cookie works' );

		wp_set_current_user( 0 );
		$this->cron->init();

		$this->assertSame( 0, $this->user_found_for_cookie( $user_id ) );

		// The test suite has already run wp_loaded.
		$this->assertSame( 10, has_action( 'shutdown', array( $this->cron, 'reconcile' ) ) );

		$this->cron->reconcile();

		$this->assertFalse( get_userdata( $user_id ) );
	}

	public function test_a_support_user_stays_logged_in_until_expiry() {
		$user_id = $this->create_support_user( MINUTE_IN_SECONDS );
		$this->cron->init();

		$this->assertSame( $user_id, $this->user_found_for_cookie( $user_id ) );
		$this->assertFalse( has_action( 'shutdown', array( $this->cron, 'reconcile' ) ) );
	}

	public function test_other_users_stay_logged_in() {
		$admin_id  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$former_id = $this->create_support_user( -1 );
		delete_user_option( $former_id, 'tl_' . self::NS . '_id', true );
		$this->cron->init();

		$this->assertSame( $admin_id, $this->user_found_for_cookie( $admin_id ) );
		$this->assertSame( $former_id, $this->user_found_for_cookie( $former_id ), 'a user who is not a support user' );
	}

	/**
	 * A stored identifier that no grant can match does not make someone a support user.
	 *
	 * @dataProvider data_identifiers_no_grant_can_match
	 *
	 * @param mixed $identifier Stored identifier.
	 */
	public function test_a_user_whose_identifier_no_grant_can_match_stays_logged_in( $identifier ) {
		$user_id = $this->create_support_user( -1 );
		update_user_option( $user_id, 'tl_' . self::NS . '_id', $identifier, true );
		$this->cron->init();

		$this->assertSame( $user_id, $this->user_found_for_cookie( $user_id ) );
		$this->assertFalse( has_action( 'shutdown', array( $this->cron, 'reconcile' ) ) );
	}

	public function data_identifiers_no_grant_can_match() {
		return array(
			'empty'        => array( '' ),
			'not a string' => array( array( 'identifier' ) ),
		);
	}

	public function test_the_check_runs_no_query_for_a_logged_in_user() {
		global $wpdb;

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->cron->init();
		get_userdata( $admin_id );
		get_user_meta( $admin_id, 'session_tokens' );

		$before = $wpdb->num_queries;

		$this->assertSame( $admin_id, $this->cron->log_out_expired_user( $admin_id ) );
		$this->assertFalse( $this->cron->log_out_expired_user( false ) );
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_a_support_user_is_logged_out_when_the_client_loads_after_wordpress_found_the_user() {
		$expired_id = $this->create_support_user( -1 );
		$active_id  = $this->create_support_user( MINUTE_IN_SECONDS );

		wp_set_current_user( $active_id );
		$this->cron->init();
		$this->assertSame( $active_id, get_current_user_id() );

		wp_set_current_user( $expired_id );
		$this->cron->init();
		$this->assertSame( 0, get_current_user_id() );
	}

	public function test_expiry_on_one_site_keeps_the_login_on_another_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a second site.' );
		}

		$user_id = $this->create_support_user( -1 );
		$blog_id = self::factory()->blog->create();
		$this->cron->init();

		add_user_to_blog( $blog_id, $user_id, 'editor' );
		switch_to_blog( $blog_id );

		try {
			update_user_option( $user_id, 'tl_' . self::NS . '_expires', time() + HOUR_IN_SECONDS );
			$found_on_other_site = $this->user_found_for_cookie( $user_id );
		} finally {
			restore_current_blog();
		}

		$this->assertSame( $user_id, $found_on_other_site );
		$this->assertSame( 0, $this->user_found_for_cookie( $user_id ) );
	}

	/**
	 * @dataProvider data_session_lengths
	 *
	 * @param int $expires_in     Seconds until access expires.
	 * @param int $session_length Seconds until the login cookie and the session end.
	 */
	public function test_a_login_lasts_no_longer_than_access( $expires_in, $session_length ) {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + $expires_in );

		$logins = array();
		$record = function ( $cookie, $expire, $expiration ) use ( &$logins ) {
			$logins[] = $expiration;
		};
		add_filter( 'send_auth_cookies', '__return_false' );
		add_action( 'set_logged_in_cookie', $record, 10, 3 );

		$support_user = new SupportUser( $this->config, new Logging( $this->config ) );
		$this->assertTrue( $support_user->maybe_login( $identifier ) );

		$sessions = \WP_Session_Tokens::get_instance( $user_id )->get_all();

		$this->assertCount( 1, $logins );
		$this->assertEqualsWithDelta( time() + $session_length, $logins[0], 2 );
		$this->assertEqualsWithDelta( time() + $session_length, $sessions[0]['expiration'], 2 );
		$this->assertFalse( has_filter( 'auth_cookie_expiration' ), 'later logins of other users keep their length' );
	}

	public function data_session_lengths() {
		return array(
			'access ends first'              => array( HOUR_IN_SECONDS, HOUR_IN_SECONDS ),
			'the WordPress session is shorter' => array( WEEK_IN_SECONDS, 2 * DAY_IN_SECONDS ),
		);
	}
}
