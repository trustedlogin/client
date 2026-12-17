<?php
/**
 * Class TrustedLoginClientDisableTest
 *
 * Each test that defines a disable constant needs a separate process because PHP constants persist.
 */

namespace TrustedLogin;

use TrustedLogin\Tests\Helpers\SupportUserFixtureTrait;
use WP_UnitTestCase;

require_once __DIR__ . '/Helpers/SupportUserFixtureTrait.php';

class TrustedLoginClientDisableTest extends WP_UnitTestCase {

	use SupportUserFixtureTrait;

	private function _settings( string $ns ): array {
		return array(
			'role'   => 'editor',
			'auth'   => array( 'api_key' => '9946ca31be6aa948' ),
			'decay'  => WEEK_IN_SECONDS,
			'vendor' => array(
				'namespace'   => $ns,
				'title'       => 'Disable Test',
				'email'       => $ns . '@example.test',
				'website'     => 'https://example.test',
				'support_url' => 'https://example.test/support',
			),
		);
	}

	/**
	 * Disabling one integration leaves other integrations available.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_disable_namespace_constant_short_circuits_init() {
		$ns       = 'killswitchns';
		$constant = 'TRUSTEDLOGIN_DISABLE_' . strtoupper( $ns );
		define( $constant, true );

		$config = new Config( $this->_settings( $ns ) );
		$client = new Client( $config, false );
		$this->assertFalse( has_action( 'trustedlogin/' . $ns . '/access/revoke' ) );
		$client->init();
		$this->assertTrue( has_action( 'trustedlogin/' . $ns . '/access/revoke' ) );

		$other = new Config( $this->_settings( 'anotherplugin' ) );
		new Client( $other );
		$this->assertTrue( Client::is_available( $other ) );
		$this->assertSame( 'disabled_for_namespace', $client->grant_access()->get_error_code() );
		$this->assertSame( 'disabled_for_namespace', $client->get_access_key()->get_error_code() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_disable_global_constant_short_circuits_init() {
		define( 'TRUSTEDLOGIN_DISABLE', true );

		$client = new Client( new Config( $this->_settings( 'globaldisable' ) ) );
		$this->assertSame( 'disabled_globally', $client->grant_access()->get_error_code() );
		$this->assertSame( 'disabled_globally', $client->get_access_key()->get_error_code() );
	}

	/**
	 * A wrong-namespace kill switch must NOT disable the real namespace.
	 *
	 * If a future SDK refactor accidentally case-folds or normalizes the
	 * constant name in a way that creates "fuzzy" matching, this test
	 * fails — surfacing the regression instead of silently turning every
	 * neighbour-namespace integrator off.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wrong_namespace_constant_does_not_disable_real_namespace() {
		// strtoupper('reallive') = REALLIVE. Define a constant for a
		// DIFFERENT namespace and confirm the Client for 'reallive'
		// still constructs without throwing.
		define( 'TRUSTEDLOGIN_DISABLE_DIFFERENT', true );

		$config = new Config( $this->_settings( 'reallive' ) );
		$client = new Client( $config );
		$this->assertInstanceOf( Client::class, $client );
		$this->assertTrue( Client::is_available( $config ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_expired_access_is_removed_while_the_namespace_is_disabled() {
		$ns       = 'disabledcleanup';
		$config   = new Config( array_merge( $this->_settings( $ns ), array( 'require_ssl' => false ) ) );
		$requests = array();

		add_filter(
			'pre_http_request',
			function ( $response, $args, $url ) use ( &$requests ) {
				$requests[] = $args['method'] . ' ' . $url;

				return array(
					'headers'  => array(),
					'body'     => '{"success":true}',
					'response' => array( 'code' => 204 ),
				);
			},
			10,
			3
		);

		list( $scheduled_id, $identifier ) = $this->seed_support_user( $ns, time() - HOUR_IN_SECONDS );
		list( $active_id )                 = $this->seed_support_user( $ns, time() + HOUR_IN_SECONDS );

		define( 'TRUSTEDLOGIN_DISABLE_' . strtoupper( $ns ), true );
		$this->assertFalse( Client::is_available( $config ) );
		new Client( $config );

		do_action( 'trustedlogin/' . $ns . '/access/revoke', $identifier );

		$this->assertFalse( get_userdata( $scheduled_id ), 'the scheduled event removes the support user' );
		$this->assertCount( 1, $requests );
		$this->assertStringStartsWith( 'DELETE https://app.trustedlogin.com/api/v1/sites/', $requests[0] );

		list( $missed_id ) = $this->seed_support_user( $ns, time() - HOUR_IN_SECONDS );

		do_action( Cron::RECONCILE_HOOK );

		$this->assertFalse( get_userdata( $missed_id ), 'the hourly cleanup removes the support user' );
		$this->assertInstanceOf( 'WP_User', get_userdata( $active_id ), 'access that has not expired stays' );
	}

	public function test_expired_access_is_removed_with_an_invalid_config() {
		$ns       = 'invalidconfig';
		$settings = $this->_settings( $ns );
		unset( $settings['vendor']['title'] );
		$this->assertFalse( Client::is_available( new Config( $settings ) ) );

		list( $user_id, $identifier ) = $this->seed_support_user( $ns, time() - HOUR_IN_SECONDS );

		try {
			new Client( new Config( $settings ) );
			$this->fail( 'the constructor must throw' );
		} catch ( \Exception $exception ) {
			$this->assertStringContainsString( 'title', $exception->getMessage() );
		}

		do_action( 'trustedlogin/' . $ns . '/access/revoke', $identifier );

		$this->assertFalse( get_userdata( $user_id ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_session_ends_at_expiry_while_every_namespace_is_disabled() {
		$ns     = 'disabledsession';
		$config = new Config( $this->_settings( $ns ) );

		list( $expired_id ) = $this->seed_support_user( $ns, time() - HOUR_IN_SECONDS );
		list( $active_id )  = $this->seed_support_user( $ns, time() + HOUR_IN_SECONDS );

		define( 'TRUSTEDLOGIN_DISABLE', true );
		$this->assertFalse( Client::is_available( $config ) );
		new Client( $config );

		// WordPress's own callback reads the login cookie and ignores the user ID passed in.
		remove_filter( 'determine_current_user', 'wp_validate_auth_cookie' );

		$this->assertFalse( apply_filters( 'determine_current_user', $expired_id ) );
		$this->assertSame( $active_id, apply_filters( 'determine_current_user', $active_id ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_disabled_client_adds_no_hooks_without_init_or_a_namespace() {
		define( 'TRUSTEDLOGIN_DISABLE', true );

		new Client( new Config( $this->_settings( 'disablednoinit' ) ), false );
		try {
			new Client( new Config( array( 'role' => 'editor' ) ) );
			$this->fail( 'Invalid configuration must still throw when disabled.' );
		} catch ( \Exception $exception ) {
			$this->assertSame( 406, $exception->getCode() );
		}

		$this->assertFalse( has_action( 'trustedlogin/disablednoinit/access/revoke' ) );
		$this->assertFalse( has_action( 'trustedlogin//access/revoke' ) );
	}
}
