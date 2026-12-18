<?php
/**
 * Class TrustedLoginClientTest
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;
use WP_Error;

class TrustedLoginClientTest extends WP_UnitTestCase {

	/**
	 * @var \TrustedLogin\Client
	 */
	private $TrustedLogin;

	/**
	 * @var \ReflectionClass
	 */
	private $TrustedLoginReflection;

	/**
	 * @var array
	 */
	private $config;

	/**
	 * @var \TrustedLogin\Logging
	 */
	private $logging;

	public function setUp(): void {

		parent::setUp();

		$config = array(
			'role'           => 'editor',
			'caps'           => array(
				'add' => array(
					'manage_options' => 'we need this to make things work real gud',
					'edit_posts'     => 'Access the posts that you created',
				),
			),
			'webhook_url'    => 'https://www.example.com/endpoint/',
			'auth'           => array(
				'api_key'     => '9946ca31be6aa948', // Public key for encrypting the securedKey
				'license_key' => 'my custom key',
			),
			'decay'          => WEEK_IN_SECONDS,
			'vendor'         => array(
				'namespace'   => 'gravityview',
				'title'       => 'GravityView',
				'email'       => 'support@gravityview.co',
				'website'     => 'https://gravityview.co',
				'support_url' => 'https://gravityview.co/support/', // Backup to redirect users if TL is down/etc
				'logo_url'    => '', // Displayed in the authentication modal
			),
			'reassign_posts' => true,
		);

		$this->config = new Config( $config );

		$this->TrustedLogin = new Client( $this->config );

		$this->TrustedLoginReflection = new \ReflectionClass( '\TrustedLogin\Client' );

		$this->logging = $this->_get_public_property( 'logging' )->getValue( $this->TrustedLogin );
	}

	public function tearDown(): void {
		parent::tearDown();
	}

	/**
	 * @param $name
	 *
	 * @return \ReflectionMethod
	 * @throws \ReflectionException
	 */
	private function _get_public_method( $name ) {

		$method = $this->TrustedLoginReflection->getMethod( $name );
		$method->setAccessible( true );

		return $method;
	}

	private function _get_public_property( $name ) {

		$prop = $this->TrustedLoginReflection->getProperty( $name );
		$prop->setAccessible( true );

		return $prop;
	}

	/**
	 * @covers \TrustedLogin\SiteAccess::get_license_key
	 */
	public function test_get_license_key() {

		$site_access = $this->_get_public_property( 'site_access' )->getValue( $this->TrustedLogin );

		$this->assertSame( $this->config->get_setting( 'auth/license_key' ), $site_access->get_license_key() );

	}

	/**
	 * @covers \TrustedLogin\Client::grant_access()
	 */
	public function test_grant_access_bad_user_cap() {
		$current = $this->factory->user->create_and_get( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $current->ID );
		$trustedlogin = new Client( $this->config );
		$expect_403   = $trustedlogin->grant_access();
		$error_data   = $expect_403->get_error_data();
		$error_code   = isset( $error_data['error_code'] ) ? $error_data['error_code'] : null;

		$this->assertEquals( $error_code, 403 );

		wp_set_current_user( 0 );
	}

	// -----------------------------------------------------------------
	//  revoke_access — return-value contract + retry queue
	// -----------------------------------------------------------------

	/**
	 * Sets up the WP-side state grant_access would have produced for
	 * $user_id: support role assignment, identifier metas, schedule cron.
	 * Returns the raw identifier the caller can pass to revoke_access().
	 */
	private function _seed_support_user(): array {
		$role_creator   = new SupportRole( $this->config, $this->logging );
		$role_creator->create();

		$support_user = new SupportUser( $this->config, $this->logging );
		$user_id      = $support_user->create();
		$this->assertIsInt( $user_id );

		$raw_identifier = Encryption::get_random_hash( $this->logging );
		$this->assertIsString( $raw_identifier );

		$cron      = new Cron( $this->config, $this->logging );
		$expiry    = time() + DAY_IN_SECONDS;
		$ok        = $support_user->setup( $user_id, $raw_identifier, $expiry, $cron );
		$this->assertNotFalse( $ok );

		return array( $user_id, $raw_identifier );
	}

	/**
	 * Short-circuit the SaaS DELETE so SiteAccess::revoke returns true.
	 * Returns the cleanup callback the caller MUST invoke in tearDown
	 * (or before the next test) so the filter doesn't leak.
	 *
	 * Also forces meets_ssl_requirement → true. PHPUnit runs in CLI
	 * with no $_SERVER['HTTPS'], so is_ssl() returns false → SiteAccess
	 * silently skips the HTTP call and returns true, bypassing the
	 * SaaS-error path we want to exercise.
	 */
	private function _stub_saas_delete( int $code = 204 ): callable {
		$filter = static function ( $preempt, $args, $url ) use ( $code ) {
			if ( false !== strpos( (string) $url, '/api/v1/sites/' )
				&& isset( $args['method'] ) && 'DELETE' === $args['method'] ) {
				return array(
					'response' => array( 'code' => $code, 'message' => '' ),
					'body'     => '',
					'headers'  => array(),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter, 9, 3 );

		$ssl_filter_tag = 'trustedlogin/' . $this->config->ns() . '/meets_ssl_requirement';
		add_filter( $ssl_filter_tag, '__return_true' );

		return static function () use ( $filter, $ssl_filter_tag ) {
			remove_filter( 'pre_http_request', $filter, 9 );
			remove_filter( $ssl_filter_tag, '__return_true' );
		};
	}

	/**
	 * @covers \TrustedLogin\Client::revoke_access()
	 *
	 * Local cleanup is the contract: when the SaaS DELETE succeeds AND
	 * the user is deleted, revoke_access returns true.
	 */
	public function test_revoke_access_returns_true_on_full_success() {
		[ $user_id, $raw ] = $this->_seed_support_user();
		$cleanup = $this->_stub_saas_delete();

		try {
			$client = new Client( $this->config, false );
			$result = $client->revoke_access( $raw );

			$this->assertTrue( $result, 'revoke_access returns true on full success' );
			$this->assertFalse( get_userdata( $user_id ), 'support user must be deleted locally' );
		} finally {
			$cleanup();
		}
	}

	/**
	 * @covers \TrustedLogin\Client::revoke_access()
	 *
	 * When the SaaS DELETE fails, revoke_access still returns true (local
	 * cleanup is the contract that matters to the caller) AND the failed
	 * secret_id is queued for retry by the cron handler.
	 */
	public function test_revoke_access_returns_true_when_saas_fails_and_queues_retry() {
		[ $user_id, $raw ] = $this->_seed_support_user();
		$cleanup = $this->_stub_saas_delete( 500 );

		try {
			$client = new Client( $this->config, false );
			$result = $client->revoke_access( $raw );

			$this->assertTrue(
				$result,
				'revoke_access returns true even when SaaS sync errors — local cleanup succeeded.'
			);
			$this->assertFalse( get_userdata( $user_id ) );

			$queue = (array) get_option( 'tl_' . $this->config->ns() . '_pending_saas_revoke', array() );
			$this->assertCount( 1, $queue, 'failed SaaS revoke must be queued for retry' );
			$this->assertNotFalse(
				wp_next_scheduled( 'trustedlogin/' . $this->config->ns() . '/site/retry_revoke' ),
				'a retry cron event must be scheduled'
			);
		} finally {
			$cleanup();
		}
	}

	/**
	 * @covers \TrustedLogin\Client::revoke_access()
	 */
	public function test_revoke_access_with_empty_identifier_returns_false() {
		$client = new Client( $this->config, false );
		$this->assertFalse( $client->revoke_access( '' ) );
	}

	// NOTE: revoke_access('all') is covered at the e2e layer
	// (tests/e2e/tests/revoke-flow.spec.ts:198 — "revoke_access('all') clears
	// every support user"). It runs in a fresh WordPress process so the
	// shared Config::ns() static and cross-test multisite state don't
	// interfere; mirroring it in PHPUnit just produces flaky duplicates.

	// -----------------------------------------------------------------
	//  grant_access existing-user → extend branch
	// -----------------------------------------------------------------

	/**
	 * Stub the SaaS POST so the envelope sync round-trip returns the
	 * minimal-success response Remote::handle_response accepts. We're
	 * exercising the local extend-vs-create branch, not the SaaS shape.
	 */
	private function _stub_saas_sites_post(): callable {
		$filter = static function ( $preempt, $args, $url ) {
			$url_string = (string) $url;

			// Vendor pubkey fetch. The envelope build path calls
			// Encryption::get_vendor_public_key() which hits the
			// vendor site over HTTPS — the test's vendor.website
			// is the live gravityview.co URL, so without this
			// stub the call goes to the network.
			if ( false !== strpos( $url_string, 'public_key' ) ) {
				return array(
					'response' => array( 'code' => 200, 'message' => 'OK' ),
					'body'     => wp_json_encode(
						array( 'publicKey' => 'aabbccddeeff00112233445566778899aabbccddeeff00112233445566778899' )
					),
					'headers'  => array( 'content-type' => 'application/json' ),
					'cookies'  => array(),
					'filename' => null,
				);
			}

			if ( false !== strpos( $url_string, '/api/v1/sites' )
				&& ( ! isset( $args['method'] ) || 'POST' === strtoupper( (string) $args['method'] ) ) ) {
				return array(
					'response' => array( 'code' => 201, 'message' => 'Created' ),
					'body'     => '{"success":true,"siteId":"abcd"}',
					'headers'  => array(),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter, 9, 3 );

		// PHPUnit runs in CLI; meets_ssl_requirement returns false by
		// default so grant_access bails before the extend branch even
		// runs. Force the per-namespace filter to true. The
		// extend-under-ssl-filter test re-asserts this filter to false
		// later in its body to exercise the explicit-fail path.
		$ssl_filter_tag = 'trustedlogin/' . $this->config->ns() . '/meets_ssl_requirement';
		add_filter( $ssl_filter_tag, '__return_true' );

		return static function () use ( $filter, $ssl_filter_tag ) {
			remove_filter( 'pre_http_request', $filter, 9 );
			remove_filter( $ssl_filter_tag, '__return_true' );
		};
	}

	public function test_delivery_manual_revoke_on_http_waits_for_https() {
		list( $user_id, $identifier ) = $this->_seed_support_user();
		$ns     = $this->config->ns();
		$ssl    = 'trustedlogin/' . $ns . '/meets_ssl_requirement';
		$queue  = 'tl_' . $ns . '_pending_saas_revoke';
		$methods = array();
		add_filter( $ssl, '__return_false', 20 );
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$methods ) {
				$methods[] = $args['method'];
				return array( 'response' => array( 'code' => 204 ), 'body' => '', 'headers' => array() );
			},
			9,
			2
		);

		$this->assertTrue( $this->TrustedLogin->revoke_access( $identifier ) );
		$this->assertFalse( get_userdata( $user_id ) );
		$this->assertSame( array( 'POST' ), $methods, 'Only the separate vendor webhook may run.' );
		$this->assertCount( 1, get_option( $queue, array() ) );

		remove_filter( $ssl, '__return_false', 20 );
		add_filter( $ssl, '__return_true' );
		$cron = new Cron( $this->config, $this->logging );
		$cron->retry_saas_revoke( 'initial' );
		$cron->retry_saas_revoke();
		$this->assertSame( array( 'POST', 'DELETE' ), $methods );
		$this->assertFalse( get_option( $queue ) );
	}

	public function test_refused_cancellation_stops_extension_before_sync() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			$grant  = $this->TrustedLogin->grant_access();
			$ns     = $this->config->ns();
			$stored = get_user_option( 'tl_' . $ns . '_revoke_id', $grant['user_id'] );
			$key    = 'tl_' . $ns . '_pending_saas_revoke';
			$before = did_action( 'trustedlogin/' . $ns . '/access/extended' );
			$queue  = array( $stored['id'] => 1, 'other' => 2 );
			update_option( $key, $queue, false );
			add_filter(
				'pre_update_option_' . $key,
				function ( $new, $old ) {
					return $old;
				},
				10,
				2
			);
			$expiry_key = 'tl_' . $ns . '_expires';
			$expiry     = time() + DAY_IN_SECONDS;
			update_user_option( $grant['user_id'], $expiry_key, $expiry );
			$result = $this->TrustedLogin->grant_access();
			$this->assertWPError( $result );
			$this->assertSame( 'revoke_cancellation_failed', $result->get_error_code() );
			$this->assertSame( $before, did_action( 'trustedlogin/' . $ns . '/access/extended' ) );
			$this->assertSame( $expiry, (int) get_user_option( $expiry_key, $grant['user_id'] ) );
			$this->assertSame( $queue, get_option( $key ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_failed_delivery_and_storage_are_reported_separately_from_local_removal() {
		list( $user_id, $identifier ) = $this->_seed_support_user();
		$ns     = $this->config->ns();
		$queue  = 'tl_' . $ns . '_pending_saas_revoke';
		$hook   = 'trustedlogin/' . $ns . '/revoke_notification_failed';
		$before = did_action( $hook );
		add_filter( 'trustedlogin/' . $ns . '/meets_ssl_requirement', '__return_false', 20 );
		add_filter( 'pre_update_option_' . $queue, '__return_false' );
		add_filter( 'pre_update_option_' . $queue . '_fallback', '__return_false' );
		add_filter(
			'pre_http_request',
			function () {
				return new WP_Error( 'offline', 'offline' );
			}
		);
		$this->assertTrue( $this->TrustedLogin->revoke_access( $identifier ) );
		$this->assertFalse( get_userdata( $user_id ) );
		$this->assertSame( $before + 1, did_action( $hook ) );
		$this->assertFalse( get_option( $queue . '_active' ) );
	}

	public function test_cron_revoke_uses_the_background_http_timeout() {
		list( $user_id, $identifier ) = $this->_seed_support_user();
		$timeouts = array();
		add_filter( 'wp_doing_cron', '__return_true' );
		add_filter( 'trustedlogin/' . $this->config->ns() . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$timeouts ) {
				if ( 'DELETE' === $args['method'] ) {
					$timeouts[] = $args['timeout'];
				}
				return array( 'response' => array( 'code' => 204 ), 'body' => '', 'headers' => array() );
			},
			9,
			2
		);
		$this->assertTrue( $this->TrustedLogin->revoke_access( $identifier ) );
		$this->assertSame( array( 15 ), $timeouts );
	}

	public function test_revoke_survives_a_refused_queue_write_until_https_returns() {
		list( $user_id, $identifier ) = $this->_seed_support_user();
		$ns      = $this->config->ns();
		$ssl     = 'trustedlogin/' . $ns . '/meets_ssl_requirement';
		$queue   = 'tl_' . $ns . '_pending_saas_revoke';
		$deletes = array();
		add_filter( $ssl, '__return_false', 20 );
		add_filter( 'pre_update_option_' . $queue, '__return_false' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$deletes ) {
				if ( 'DELETE' === $args['method'] ) {
					$deletes[] = basename( $url );
				}
				return array( 'response' => array( 'code' => 204 ), 'body' => '', 'headers' => array() );
			},
			9,
			3
		);
		$revoker = new Revoker( $this->config, $this->logging );
		$id      = $revoker->get_revoke_id( $user_id );
		$this->assertTrue( $this->TrustedLogin->revoke_access( $identifier ) );
		$this->assertFalse( get_userdata( $user_id ) );
		$this->assertSame( array(), $deletes );
		$this->assertFalse( get_option( $queue ) );
		remove_filter( $ssl, '__return_false', 20 );
		add_filter( $ssl, '__return_true' );
		$cron = new Cron( $this->config, $this->logging );
		$cron->retry_saas_revoke( 'initial' );
		$cron->retry_saas_revoke( 'initial' );
		$this->assertSame( array( $id ), $deletes );
	}

	public function test_legacy_cron_rechecks_cancelled_entries_and_direct_retry_still_sends() {
		$ns = $this->config->ns();
		$hook = 'trustedlogin/' . $ns . '/site/retry_revoke';
		add_filter( 'trustedlogin/' . $ns . '/meets_ssl_requirement', '__return_true' );
		$sent = array();
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$sent ) {
			$sent[] = basename( $url );
			return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '{"deleted":false}' );
		}, 10, 3 );
		add_action( $hook, function () {
			$this->assertTrue( $this->TrustedLogin->retry_saas_revoke( 'cancelled' ) );
		} );
		do_action( $hook );
		$this->assertSame( array(), $sent );
		$this->assertTrue( $this->TrustedLogin->retry_saas_revoke( 'direct' ) );
		$this->assertSame( array( 'direct' ), $sent );
	}

	public function test_extension_removes_a_notice_hidden_by_the_fallback_option() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			$grant = $this->TrustedLogin->grant_access();
			$ns = $this->config->ns();
			$id = get_user_option( 'tl_' . $ns . '_revoke_id', $grant['user_id'] )['id'];
			$key = 'tl_' . $ns . '_pending_saas_revoke';
			update_option( $key, array( $id => 1, 'other' => 2 ), false );
			update_option( $key . '_fallback', array( $id => -1 ), false );

			$this->assertSame( 'extend', $this->TrustedLogin->grant_access()['type'] );
			$this->assertSame( array( 'other' => 2 ), get_option( $key ) );
			$this->assertFalse( get_option( $key . '_fallback' ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_extension_cannot_commit_during_a_successful_expiry_delete() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			$grant = $this->TrustedLogin->grant_access();
			$ns = $this->config->ns();
			update_user_option( $grant['user_id'], 'tl_' . $ns . '_expires', time() - 1 );
			$extension = null;
			add_filter( 'pre_http_request', function ( $pre, $args ) use ( &$extension ) {
				if ( 'DELETE' !== $args['method'] ) {
					return $pre;
				}
				$extension = $this->TrustedLogin->grant_access();
				return array( 'response' => array( 'code' => 201 ), 'body' => '{"deleted":true}', 'headers' => array() );
			}, 10, 2 );

			$revoker = new Revoker( $this->config, $this->logging );
			$removed = $revoker->revoke( $grant['identifier'], false, true );
			$this->assertWPError( $extension );
			$this->assertSame( 'revoke_cancellation_failed', $extension->get_error_code() );
			$this->assertTrue( $removed );
			$this->assertFalse( get_userdata( $grant['user_id'] ) );
			$this->assertSame( 'new', $this->TrustedLogin->grant_access()['type'] );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_revoke_cannot_run_during_an_extension_and_works_once_it_finishes() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			$grant = $this->TrustedLogin->grant_access();
			$this->assertIsArray( $grant );
			$ns         = $this->config->ns();
			$identifier = get_user_option( 'tl_' . $ns . '_id', $grant['user_id'] );
			$revoked    = did_action( 'trustedlogin/' . $ns . '/access/revoked' );
			$during     = array();
			$deletes    = 0;
			add_filter(
				'pre_http_request',
				function ( $pre, $args, $url ) use ( &$during, &$deletes, $identifier ) {
					if ( 'DELETE' === $args['method'] ) {
						++$deletes;
						return array( 'response' => array( 'code' => 204 ), 'body' => '', 'headers' => array() );
					}
					$is_sync = 'POST' === $args['method'] && false !== strpos( $url, '/api/v1/sites' );
					if ( $is_sync ) {
						$during[] = $this->TrustedLogin->revoke_access( $identifier );
					}
					return $pre;
				},
				8,
				3
			);

			$extension = $this->TrustedLogin->grant_access();

			$this->assertCount( 1, $during, 'fixture: the revoke must have run while the extension waited for TrustedLogin' );
			$this->assertWPError( $during[0] );
			$this->assertSame( 'revoke_in_progress', $during[0]->get_error_code() );
			$this->assertIsArray( $extension );
			$this->assertSame( 'extend', $extension['type'] );
			$this->assertInstanceOf( \WP_User::class, get_userdata( $grant['user_id'] ) );
			$this->assertSame( 0, $deletes, 'TrustedLogin must not be told to revoke the grant it is extending' );
			$this->assertFalse( get_option( 'tl_' . $ns . '_pending_saas_revoke' ) );
			$this->assertSame( $revoked, did_action( 'trustedlogin/' . $ns . '/access/revoked' ) );

			$this->assertTrue( $this->TrustedLogin->revoke_access( $identifier ) );
			$this->assertFalse( get_userdata( $grant['user_id'] ) );
			$this->assertSame( 1, $deletes );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_delivery_successful_extension_supersedes_only_its_own_old_revoke() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			$grant = $this->TrustedLogin->grant_access();
			$this->assertIsArray( $grant );
			$ns     = $this->config->ns();
			$stored = get_user_option( 'tl_' . $ns . '_revoke_id', $grant['user_id'] );
			$cron   = new Cron( $this->config, $this->logging );
			$this->assertTrue( $cron->queue_saas_revoke_retry( $stored['id'], 2 ) );
			$this->assertTrue( $cron->queue_saas_revoke_retry( 'unrelated' ) );

			$extension = $this->TrustedLogin->grant_access();
			$this->assertSame( 'extend', $extension['type'] );
			$this->assertSame( $stored, get_user_option( 'tl_' . $ns . '_revoke_id', $extension['user_id'] ) );
			$this->assertSame( array( 'unrelated' => 1 ), get_option( 'tl_' . $ns . '_pending_saas_revoke' ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * An extension cancels the grant's pending revoke before it asks TrustedLogin.
	 * When TrustedLogin refuses, the support user is removed, so the revoke is due again.
	 */
	public function test_failed_extension_returns_an_error_and_keeps_the_pending_revoke() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			$grant = $this->TrustedLogin->grant_access();
			$this->assertIsArray( $grant );
			$ns     = $this->config->ns();
			$stored = get_user_option( 'tl_' . $ns . '_revoke_id', $grant['user_id'] );
			$cron   = new Cron( $this->config, $this->logging );
			$this->assertTrue( $cron->queue_saas_revoke_retry( $stored['id'], 2 ) );
			$this->assertTrue( $cron->queue_saas_revoke_retry( 'unrelated' ) );
			$extended = did_action( 'trustedlogin/' . $ns . '/access/extended' );

			$synced = 0;
			add_filter(
				'pre_http_request',
				function ( $pre, $args, $url ) use ( &$synced ) {
					$is_sync = 'POST' === $args['method'] && false !== strpos( $url, '/api/v1/sites' );
					if ( ! $is_sync ) {
						return $pre;
					}
					++$synced;
					return array( 'response' => array( 'code' => 500 ), 'body' => '', 'headers' => array() );
				},
				10,
				3
			);

			$result = $this->TrustedLogin->grant_access();

			$this->assertWPError( $result );
			$this->assertSame( 1, $synced, 'the extension must have been refused by TrustedLogin, not stopped earlier' );
			$data = $result->get_error_data();
			$this->assertIsArray( $data );
			$this->assertArrayHasKey( 'status_code', $data );
			$this->assertSame( 503, $data['status_code'] );
			$support_user = new SupportUser( $this->config, $this->logging );
			$this->assertFalse( $support_user->exists(), 'the support user is removed from the site' );
			$pending = get_option( 'tl_' . $ns . '_pending_saas_revoke' );
			$this->assertIsArray( $pending );
			ksort( $pending );
			$expected = array( $stored['id'] => 2, 'unrelated' => 1 );
			ksort( $expected );
			$this->assertSame( $expected, $pending );
			$this->assertSame( $extended, did_action( 'trustedlogin/' . $ns . '/access/extended' ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * An older Cron class drops a pending revoke when this method returns true.
	 */
	public function test_direct_retry_reports_failure_without_https_and_while_the_grant_is_busy() {
		$ns   = $this->config->ns();
		$ssl  = 'trustedlogin/' . $ns . '/meets_ssl_requirement';
		$sent = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$sent ) {
				$sent[] = $args['method'] . ' ' . basename( $url );
				return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
			},
			10,
			3
		);

		add_filter( $ssl, '__return_false' );
		$this->assertFalse( $this->TrustedLogin->retry_saas_revoke( 'pending' ), 'without HTTPS' );
		remove_filter( $ssl, '__return_false' );
		add_filter( $ssl, '__return_true' );

		$lock = RevokeLock::acquire( $ns, 'pending' );
		$this->assertNotNull( $lock );
		$this->assertFalse( $this->TrustedLogin->retry_saas_revoke( 'pending' ), 'while the grant is locked' );
		$this->assertSame( array(), $sent );

		unset( $lock );
		$this->assertTrue( $this->TrustedLogin->retry_saas_revoke( 'pending' ) );
		$this->assertSame( array( 'DELETE pending' ), $sent );
	}

	public function test_revoke_uses_the_confirmed_grant_id_when_the_site_hash_is_unavailable() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}

		$cleanup = $this->_stub_saas_sites_post();
		$sent    = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$sent ) {
				if ( 'DELETE' === $args['method'] ) {
					$this->assertSame( 3, (int) $args['timeout'] );
					$sent[] = basename( $url );
					return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
				}
				if ( 'POST' === $args['method'] && false !== strpos( $url, '/api/v1/sites' ) ) {
					$sent[] = json_decode( $args['body'], true )['secretId'];
				}
				return $pre;
			},
			8,
			3
		);
		$ns = $this->config->ns();
		$cron = new Cron( $this->config, $this->logging );
		$cron->init();
		try {
			$grant = $this->TrustedLogin->grant_access();
			$this->assertIsArray( $grant );
			$id = get_user_option( 'tl_' . $ns . '_id', $grant['user_id'] );
			delete_user_option( $grant['user_id'], 'tl_' . $ns . '_site_hash', true );
			$this->assertTrue( $this->TrustedLogin->revoke_access( $id ) );
			$this->assertFalse( get_userdata( $grant['user_id'] ) );
			$this->assertCount( 2, $sent );
			$this->assertSame( $sent[0], $sent[1] );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_revoke_ignores_a_stored_id_for_a_different_site_or_an_invalid_record() {
		list( $user_id, $raw ) = $this->_seed_support_user();
		$revoker  = new Revoker( $this->config, $this->logging );
		$endpoint = new Endpoint( $this->config, $this->logging );
		$expected = $endpoint->generate_secret_id( $raw );
		$this->assertIsString( $expected );
		$other = array( 'site' => 'https://different.example', 'id' => str_repeat( 'b', 32 ) );
		foreach ( array( $other, (object) $other, array( 'site' => get_site_url(), 'id' => 'invalid' ) ) as $stored ) {
			update_user_option( $user_id, 'tl_' . $this->config->ns() . '_revoke_id', $stored );
			$this->assertSame( $expected, $revoker->get_revoke_id( $user_id ) );
		}
	}

	public function test_an_unscheduled_grant_keeps_its_expiry_and_can_be_extended() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		$hook    = 'trustedlogin/' . $this->config->ns() . '/access/revoke';
		$block   = function ( $pre, $event ) use ( $hook ) {
			return $hook === $event->hook ? false : $pre;
		};
		add_filter( 'pre_schedule_event', $block, 10, 2 );
		try {
			$grant = $this->TrustedLogin->grant_access();
			remove_filter( 'pre_schedule_event', $block );
			$this->assertIsArray( $grant );
			$user = new SupportUser( $this->config, $this->logging );
			$args = array( $user->get_user_identifier( $grant['user_id'] ), 'expiry' );
			$this->assertFalse( wp_next_scheduled( $hook, $args ) );
			$this->assertSame( $grant['expiry'], (int) $user->get_expiration( get_userdata( $grant['user_id'] ) ) );
			$extended = $this->TrustedLogin->grant_access();
			$this->assertIsArray( $extended );
			$this->assertSame( 'extend', $extended['type'] );
			$this->assertSame( $extended['expiry'], wp_next_scheduled( $hook, $args ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_extension_replaces_a_legacy_local_timestamp_without_guessing_its_offset() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		try {
			update_option( 'timezone_string', '' );
			update_option( 'gmt_offset', 9.5 );
			list( $user_id, $raw ) = $this->_seed_support_user();
			$user   = new SupportUser( $this->config, $this->logging );
			$legacy = $this->config->get_expiration_timestamp( DAY_IN_SECONDS, false );
			$this->assertTrue( $user->extend( $user_id, $raw, $legacy ) );
			update_option( 'gmt_offset', -8 );
			$this->assertSame( $legacy, (int) $user->get_expiration( get_userdata( $user_id ) ) );

			$extended = $this->TrustedLogin->grant_access();
			$this->assertIsArray( $extended );
			$this->assertSame( 'extend', $extended['type'] );
			$this->assertSame( $user_id, $extended['user_id'] );
			$this->assertEqualsWithDelta( time() + WEEK_IN_SECONDS, $extended['expiry'], 5 );
			$this->assertSame( $extended['expiry'], (int) $user->get_expiration( get_userdata( $user_id ) ) );
			$hook = 'trustedlogin/' . $this->config->ns() . '/access/revoke';
			$this->assertSame( $extended['expiry'], wp_next_scheduled( $hook, array( $user->get_user_identifier( $user_id ), 'expiry' ) ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_grant_stops_when_wordpress_cannot_store_its_expiry() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$cleanup = $this->_stub_saas_sites_post();
		$key     = 'tl_' . $this->config->ns() . '_expires';
		add_filter(
			'update_user_metadata',
			function ( $pre, $user_id, $meta_key ) use ( $key ) {
				return substr( $meta_key, -strlen( $key ) ) === $key ? false : $pre;
			},
			10,
			3
		);
		try {
			$grant = $this->TrustedLogin->grant_access();
			$this->assertWPError( $grant );
			$this->assertSame( 'expiration_not_saved', $grant->get_error_code() );
			$this->assertFalse( email_exists( $this->config->get_setting( 'vendor/email' ) ) );
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	public function test_grant_and_extension_use_one_utc_expiry_across_timezones() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin_id );
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}

		$cleanup = $this->_stub_saas_sites_post();
		$sent    = array();
		$record  = function ( $pre, $args, $url ) use ( &$sent ) {
			if ( 'POST' === $args['method'] && false !== strpos( $url, '/api/v1/sites' ) ) {
				$body   = json_decode( $args['body'], true );
				$sent[] = $body['expiresAt'];
			}
			return $pre;
		};
		add_filter( 'pre_http_request', $record, 8, 3 );
		$user = new SupportUser( $this->config, $this->logging );

		try {
			update_option( 'timezone_string', '' );
			foreach ( array( 'new' => -8, 'extend' => 9.5 ) as $type => $offset ) {
				update_option( 'gmt_offset', $offset );
				$grant = $this->TrustedLogin->grant_access();
				$this->assertIsArray( $grant );
				$this->assertSame( $type, $grant['type'] );
				$this->assertSame( end( $sent ), $grant['expiry'] );
				$this->assertEqualsWithDelta( time() + WEEK_IN_SECONDS, $grant['expiry'], 5 );
				$account = get_userdata( $grant['user_id'] );
				$this->assertSame( $grant['expiry'], (int) $user->get_expiration( $account ) );
				$this->assertSame( human_time_diff( time(), $grant['expiry'] ), $user->get_expiration( $account, true ) );
				$hook = 'trustedlogin/' . $this->config->ns() . '/access/revoke';
				$this->assertSame( $grant['expiry'], wp_next_scheduled( $hook, array( $user->get_user_identifier( $account ), 'expiry' ) ) );
				if ( 'new' === $type ) {
					sleep( 1 );
				}
			}
			$this->assertCount( 2, $sent );
		} finally {
			remove_filter( 'pre_http_request', $record, 8 );
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @covers \TrustedLogin\Client::grant_access()
	 *
	 * When a support user already exists, grant_access detects it via
	 * SupportUser::exists() and routes to the extend_access path, which
	 * returns array['type'='extend'].
	 */
	public function test_grant_access_routes_existing_user_through_extend() {
		$admin = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );
		// On multisite, only super admins have create_users — without
		// this the grant_access cap check returns no_cap_create_users
		// before the grant chain runs.
		if ( function_exists( 'grant_super_admin' ) ) {
			grant_super_admin( $admin->ID );
		}

		$cleanup = $this->_stub_saas_sites_post();

		try {
			$client = new Client( $this->config, false );

			$first = $client->grant_access();
			$this->assertIsArray( $first, 'first grant_access should succeed' );
			$this->assertSame( 'new', $first['type'] );
			$first_user_id = $first['user_id'];
			$first_expiry  = (int) $first['expiry'];

			// Sleep so the second expiration timestamp differs from the
			// first by enough to assert "moved forward" cleanly.
			sleep( 1 );

			$second = $client->grant_access();
			$this->assertIsArray( $second, 'second grant_access should succeed' );
			$this->assertSame( 'extend', $second['type'], 'existing user should route through extend' );
			$this->assertSame( $first_user_id, $second['user_id'], 'extend reuses the same user' );
			$this->assertGreaterThan(
				$first_expiry,
				(int) $second['expiry'],
				'extend must move the expiration forward'
			);
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @covers \TrustedLogin\Client::grant_access()
	 *
	 * The extend branch checks meets_ssl_requirement BEFORE any local
	 * mutation. Filter to false → grant_access returns
	 * fails_ssl_requirement instead of touching the cron schedule.
	 */
	public function test_extend_branch_short_circuits_under_ssl_filter() {
		$admin = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );
		if ( function_exists( 'grant_super_admin' ) ) {
			grant_super_admin( $admin->ID );
		}

		$cleanup = $this->_stub_saas_sites_post();

		try {
			$client = new Client( $this->config, false );
			$first  = $client->grant_access();
			$this->assertIsArray( $first );

			add_filter( 'trustedlogin/' . $this->config->ns() . '/meets_ssl_requirement', '__return_false' );
			try {
				$result = $client->grant_access();
				$this->assertInstanceOf( WP_Error::class, $result );
				$this->assertSame( 'fails_ssl_requirement', $result->get_error_code() );
			} finally {
				remove_filter( 'trustedlogin/' . $this->config->ns() . '/meets_ssl_requirement', '__return_false' );
			}
		} finally {
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * @covers \TrustedLogin\Client::grant_access()
	 *
	 * When the identifier cannot be read back after setup, the grant fails
	 * and the support user it created is removed, so no user without an
	 * identifier is left holding the support role.
	 */
	public function test_grant_access_removes_the_user_when_the_identifier_is_not_saved() {
		$admin = $this->factory->user->create_and_get( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin->ID );
		if ( function_exists( 'grant_super_admin' ) ) {
			grant_super_admin( $admin->ID );
		}

		$cleanup    = $this->_stub_saas_sites_post();
		$identifier = 'get_user_option_tl_' . $this->config->ns() . '_id';
		add_filter( $identifier, '__return_empty_string' );

		try {
			$client = new Client( $this->config, false );
			$result = $client->grant_access();

			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'support_user_setup_failed', $result->get_error_code() );
			$this->assertFalse( email_exists( $this->config->get_setting( 'vendor/email' ) ), 'the support user created by the failed grant must be removed' );
		} finally {
			remove_filter( $identifier, '__return_empty_string' );
			$cleanup();
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Signs in an administrator who may grant access and answers every request the grant sends.
	 *
	 * @return \ArrayObject Requests to create or update a grant at TrustedLogin, as "METHOD url".
	 */
	private function _start_granting() {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}

		$this->_stub_saas_sites_post();
		$synced = new \ArrayObject();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $synced ) {
				$is_sync = 'POST' === $args['method'] && false !== strpos( $url, '/api/v1/sites' );
				if ( $is_sync ) {
					$synced[] = $args['method'] . ' ' . $url;
				}
				if ( false !== $pre ) {
					return $pre;
				}

				return array(
					'response' => array( 'code' => 200 ),
					'body'     => '',
					'headers'  => array(),
				);
			},
			10,
			3
		);

		return $synced;
	}

	/**
	 * @covers \TrustedLogin\Client::grant_access
	 */
	public function test_a_successful_extension_is_announced_once_with_the_site_the_reference_and_the_access_key() {
		$this->_start_granting();
		$ns        = $this->config->ns();
		$announced = array();
		add_action(
			'trustedlogin/' . $ns . '/access/extended',
			function ( $data ) use ( &$announced ) {
				$announced[] = $data;
			}
		);
		$_POST['reference_id'] = 'ticket-4821';

		try {
			$this->assertSame( 'new', $this->TrustedLogin->grant_access()['type'] );
			$this->assertSame( array(), $announced, 'a new grant is not an extension' );

			$this->assertSame( 'extend', $this->TrustedLogin->grant_access()['type'] );
		} finally {
			unset( $_POST['reference_id'] );
			wp_set_current_user( 0 );
		}

		$expected = array(
			'url'        => get_site_url(),
			'ns'         => $ns,
			'action'     => 'extended',
			'ref'        => 'ticket-4821',
			'access_key' => hash( 'sha256', 'my custom key' ),
		);
		$this->assertSame( array( $expected ), $announced );
	}

	/**
	 * A grant made by an older Client has no stored grant ID.
	 *
	 * @covers \TrustedLogin\Client::grant_access
	 */
	public function test_an_extension_stores_the_grant_id_for_a_grant_that_had_none() {
		$this->_start_granting();
		$key = 'tl_' . $this->config->ns() . '_revoke_id';

		try {
			$grant  = $this->TrustedLogin->grant_access();
			$stored = get_user_option( $key, $grant['user_id'] );
			$this->assertIsArray( $stored, 'fixture: the new grant stored its ID' );
			delete_user_option( $grant['user_id'], $key );
			$this->assertFalse( get_user_option( $key, $grant['user_id'] ), 'fixture: the stored ID is gone' );

			$this->assertSame( 'extend', $this->TrustedLogin->grant_access()['type'] );
		} finally {
			wp_set_current_user( 0 );
		}

		$this->assertSame( $stored, get_user_option( $key, $grant['user_id'] ) );
	}

	/**
	 * Another request can remove the grant after the extension has looked it up.
	 *
	 * @covers \TrustedLogin\Client::grant_access
	 */
	public function test_an_extension_stops_before_asking_trustedlogin_when_the_grant_was_removed_while_it_waited() {
		global $wpdb;

		$synced     = $this->_start_granting();
		$ns         = $this->config->ns();
		$expiry_key = 'tl_' . $ns . '_expires';
		$expiry     = time() + DAY_IN_SECONDS;

		try {
			$grant   = $this->TrustedLogin->grant_access();
			$user_id = $grant['user_id'];
			update_user_option( $user_id, $expiry_key, $expiry );
			$extended = did_action( 'trustedlogin/' . $ns . '/access/extended' );
			$before   = count( $synced );

			// The other request finishes as this one takes the lock. Its write does not reach this request's object cache.
			$removed = null;
			add_filter(
				'query',
				function ( $query ) use ( &$removed, $wpdb, $user_id, $ns ) {
					$takes_lock = null === $removed && 0 === strpos( $query, 'INSERT IGNORE INTO' ) && false !== strpos( $query, 'tl_lock_' );
					if ( $takes_lock ) {
						$removed = 0;
						$removed = $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", $user_id, 'tl_' . $ns . '_site_hash' ) );
					}

					return $query;
				}
			);

			$result = $this->TrustedLogin->grant_access();
		} finally {
			wp_set_current_user( 0 );
		}

		$this->assertSame( 1, $removed, 'fixture: the grant must be removed while the extension runs' );
		$this->assertWPError( $result );
		$this->assertSame( 'revoke_cancellation_failed', $result->get_error_code() );
		$this->assertCount( $before, $synced, 'TrustedLogin is not asked to extend the grant' );
		$this->assertSame( $expiry, (int) get_user_option( $expiry_key, $user_id ) );
		$this->assertSame( $extended, did_action( 'trustedlogin/' . $ns . '/access/extended' ) );
	}
}
