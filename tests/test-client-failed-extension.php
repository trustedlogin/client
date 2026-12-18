<?php
/**
 * Integration tests for an extension of support access that cannot be saved at TrustedLogin.
 *
 * The support user is removed. The site must be left the way a revoke leaves it,
 * and TrustedLogin and the vendor's integrations must learn that access ended.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class ClientFailedExtensionTest extends WP_UnitTestCase {

	const NS = 'extension-vendor';

	/**
	 * @var Client
	 */
	private $client;

	/**
	 * @var Config
	 */
	private $config;

	/**
	 * Whether TrustedLogin answers a request to create or extend a grant with an error.
	 *
	 * @var bool
	 */
	private $refusing = false;

	/**
	 * How many requests to create or extend a grant were sent.
	 *
	 * @var int
	 */
	private $grant_requests = 0;

	/**
	 * URLs of the revoke requests that were sent.
	 *
	 * @var string[]
	 */
	private $revoke_requests = array();

	/**
	 * Whether the vendor's website fails to return its public key.
	 *
	 * @var bool
	 */
	private $key_unreachable = false;

	/**
	 * Whether user queries find nobody from the moment TrustedLogin refuses.
	 *
	 * @var bool
	 */
	private $hide_users_once_refused = false;

	public function setUp(): void {
		parent::setUp();

		$this->refusing                = false;
		$this->grant_requests          = 0;
		$this->revoke_requests         = array();
		$this->key_unreachable         = false;
		$this->hide_users_once_refused = false;

		// The retry handler runs once per firing of its action and remembers the last firing in this global.
		unset( $GLOBALS['trustedlogin_retry_runs'][ 'trustedlogin/' . self::NS . '/site/retry_revoke' ] );

		// The email has no {hash}: an account left on a network would block the next grant.
		$this->config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array(
					'api_key' => '0123456789abcdef',
				),
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => 'Extension Vendor',
					'email'       => 'support@extension-vendor.example.test',
					'website'     => 'https://extension-vendor.example.test',
					'support_url' => 'https://extension-vendor.example.test/support/',
				),
			)
		);
		$this->client = new Client( $this->config );

		add_filter( 'trustedlogin/' . self::NS . '/meets_ssl_requirement', '__return_true' );
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		wp_set_current_user( $admin );
	}

	public function tearDown(): void {
		wp_set_current_user( 0 );
		parent::tearDown();
	}

	/**
	 * Answers every HTTP request, so no test reaches the network.
	 *
	 * @param false|array|\WP_Error $pre  Response set by an earlier callback.
	 * @param array                 $args Request arguments.
	 * @param string                $url  Request URL.
	 *
	 * @return array
	 */
	public function answer_request( $pre, $args, $url ) {
		$method    = isset( $args['method'] ) ? strtoupper( (string) $args['method'] ) : 'GET';
		$sites_url = Remote::API_URL . 'sites';
		$is_grant  = 'POST' === $method && $sites_url === $url;
		$is_revoke = 'DELETE' === $method && 0 === strpos( $url, $sites_url . '/' );
		$is_key    = false !== strpos( $url, 'public_key' );

		$code = 200;
		$body = '';
		if ( $is_revoke ) {
			$this->revoke_requests[] = $url;
			$code                    = 204;
		} elseif ( $is_grant ) {
			++$this->grant_requests;
			$code = $this->refusing ? 500 : 201;
			$body = $this->refusing ? '' : '{"success":true}';

			$hide_users = $this->refusing && $this->hide_users_once_refused;
			if ( $hide_users ) {
				add_filter( 'users_pre_query', '__return_empty_array' );
			}
		} elseif ( $is_key ) {
			$code = $this->key_unreachable ? 503 : 200;
			$body = $this->key_unreachable ? '' : '{"publicKey":"aabbccddeeff00112233445566778899aabbccddeeff00112233445566778899"}';
		}

		return array(
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'body'     => $body,
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Grants access.
	 *
	 * @return array The grant, with the ID that TrustedLogin knows it by as `grant_id`.
	 */
	private function grant_access() {
		$grant = $this->client->grant_access();
		$this->assertIsArray( $grant, 'fixture: access must be granted' );
		$this->assertSame( 'new', $grant['type'], 'fixture: this must be a new grant' );

		$stored = get_user_option( 'tl_' . self::NS . '_revoke_id', $grant['user_id'] );
		$this->assertIsArray( $stored, 'fixture: the grant stored its ID' );
		$grant['grant_id'] = $stored['id'];

		return $grant;
	}

	/**
	 * Asks to extend access while TrustedLogin refuses.
	 *
	 * @return \WP_Error
	 */
	private function fail_to_extend() {
		$sent           = $this->grant_requests;
		$this->refusing = true;
		$result         = $this->client->grant_access();
		$this->refusing = false;

		$this->assertWPError( $result );
		$this->assertSame( $sent + 1, $this->grant_requests, 'fixture: TrustedLogin must have been asked, and must have refused' );

		return $result;
	}

	/**
	 * Makes WordPress refuse to store a new expiry for a grant.
	 *
	 * @param int $user_id Support user.
	 *
	 * @return int The expiry the grant keeps.
	 */
	private function refuse_the_expiry_write( $user_id ) {
		$expires = 'tl_' . self::NS . '_expires';
		$ends    = time() + HOUR_IN_SECONDS;
		update_user_option( $user_id, $expires, $ends );
		add_filter(
			'update_user_metadata',
			function ( $pre, $object_id, $meta_key ) use ( $expires ) {
				return substr( $meta_key, -strlen( $expires ) ) === $expires ? false : $pre;
			},
			10,
			3
		);

		return $ends;
	}

	/**
	 * Reads the revokes that wait to be sent to TrustedLogin.
	 *
	 * @return array<string, int> Grant IDs and their attempt counts.
	 */
	private function waiting_revokes() {
		$queue = new RevokeQueue( self::NS );

		return $queue->read( true );
	}

	public function test_the_support_users_posts_and_files_go_to_an_administrator() {
		$grant = $this->grant_access();
		$agent = $grant['user_id'];
		$post  = self::factory()->post->create(
			array(
				'post_author' => $agent,
				'post_status' => 'publish',
			)
		);
		$file  = self::factory()->attachment->create( array( 'post_author' => $agent ) );

		$this->fail_to_extend();

		$this->assertFalse( SupportUserQuery::is_on_site( $agent ), 'fixture: the support user must have been removed' );

		$statuses = array(
			$post => 'publish',
			$file => 'inherit',
		);
		foreach ( $statuses as $post_id => $status ) {
			$kept = get_post( $post_id );
			$this->assertInstanceOf( \WP_Post::class, $kept );
			$this->assertSame( $status, $kept->post_status );

			$owner = get_userdata( (int) $kept->post_author );
			$this->assertInstanceOf( \WP_User::class, $owner );
			$this->assertNotSame( $agent, $owner->ID );
			$this->assertContains( 'administrator', $owner->roles );
		}
	}

	public function test_trustedlogin_is_asked_to_revoke_the_grant_on_the_next_retry() {
		$retry = 'trustedlogin/' . self::NS . '/site/retry_revoke';
		$grant = $this->grant_access();
		$this->assertSame( array(), $this->waiting_revokes(), 'fixture: a new grant leaves nothing to revoke' );
		$this->assertFalse( wp_next_scheduled( $retry ), 'fixture: no retry is scheduled' );

		$this->fail_to_extend();

		$this->assertSame( array( $grant['grant_id'] => 1 ), $this->waiting_revokes() );
		$this->assertSame( array(), $this->revoke_requests, 'nothing is sent while TrustedLogin is refusing' );
		$this->assertNotFalse( wp_next_scheduled( $retry ) );

		do_action( $retry );

		$this->assertSame( array( Remote::API_URL . 'sites/' . $grant['grant_id'] ), $this->revoke_requests );
		$this->assertSame( array(), $this->waiting_revokes() );
	}

	public function test_a_revoke_that_was_already_waiting_keeps_its_attempt_count() {
		$grant = $this->grant_access();
		$cron  = new Cron( $this->config, new Logging( $this->config ) );
		$this->assertTrue( $cron->queue_saas_revoke_retry( $grant['grant_id'], 3 ) );
		$this->assertTrue( $cron->queue_saas_revoke_retry( 'another-grant', 2 ) );

		$this->fail_to_extend();

		$waiting  = $this->waiting_revokes();
		$expected = array(
			$grant['grant_id'] => 3,
			'another-grant'    => 2,
		);
		ksort( $waiting );
		ksort( $expected );
		$this->assertSame( $expected, $waiting );
	}

	public function test_the_removal_is_announced_once_as_revoked_access() {
		$announced = array();
		add_action(
			'trustedlogin/' . self::NS . '/access/revoked',
			function ( $data ) use ( &$announced ) {
				$announced[] = $data;
			}
		);
		$reported = 0;
		add_action(
			'trustedlogin/' . self::NS . '/revoke_notification_failed',
			function () use ( &$reported ) {
				++$reported;
			}
		);
		$this->grant_access();
		$this->assertSame( array(), $announced, 'fixture: a new grant is not a revoke' );

		$this->fail_to_extend();

		$expected = array(
			'url'    => get_site_url(),
			'ns'     => self::NS,
			'action' => 'revoked',
		);
		$this->assertSame( array( $expected ), $announced );
		$this->assertSame( 0, $reported, 'the revoke was stored, so no failure is reported' );
	}

	public function test_a_revoke_that_wordpress_cannot_store_is_reported() {
		$key      = 'tl_' . self::NS . '_pending_saas_revoke';
		$reported = array();
		add_action(
			'trustedlogin/' . self::NS . '/revoke_notification_failed',
			function ( $user_id ) use ( &$reported ) {
				$reported[] = $user_id;
			}
		);
		$grant        = $this->grant_access();
		$refuse_write = function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . $key, $refuse_write, 10, 2 );
		add_filter( 'pre_update_option_' . $key . '_fallback', $refuse_write, 10, 2 );

		$this->fail_to_extend();

		$this->assertFalse( get_option( $key ), 'fixture: the queue option must have refused the write' );
		$this->assertFalse( get_option( $key . '_fallback' ), 'fixture: the fallback option must have refused the write' );
		$this->assertSame( array( $grant['user_id'] ), $reported );
	}

	/**
	 * A listener may act on the grant, so it must not run while the grant is locked.
	 */
	public function test_integrations_are_told_after_the_grant_is_unlocked() {
		$key          = 'tl_' . self::NS . '_pending_saas_revoke';
		$grant        = $this->grant_access();
		$unlocked     = array();
		$try_the_lock = function () use ( &$unlocked, $grant ) {
			$lock                         = RevokeLock::acquire( self::NS, $grant['grant_id'] );
			$unlocked[ current_filter() ] = null !== $lock;
		};
		add_action( 'trustedlogin/' . self::NS . '/revoke_notification_failed', $try_the_lock );
		add_action( 'trustedlogin/' . self::NS . '/access/revoked', $try_the_lock );
		$refuse_write = function ( $value, $old_value ) {
			return $old_value;
		};
		add_filter( 'pre_update_option_' . $key, $refuse_write, 10, 2 );
		add_filter( 'pre_update_option_' . $key . '_fallback', $refuse_write, 10, 2 );

		$this->fail_to_extend();

		$expected = array(
			'trustedlogin/' . self::NS . '/revoke_notification_failed' => true,
			'trustedlogin/' . self::NS . '/access/revoked' => true,
		);
		$this->assertSame( $expected, $unlocked );
	}

	public function test_access_can_be_granted_again() {
		$first = $this->grant_access();

		$this->fail_to_extend();
		$second = $this->client->grant_access();

		$this->assertNotWPError( $second );
		$this->assertSame( 'new', $second['type'] );
		$this->assertFalse( get_userdata( $first['user_id'] ), 'the first support user is deleted, on a network too' );

		$support_user = new SupportUser( $this->config, new Logging( $this->config ) );
		$this->assertSame( $second['user_id'], $support_user->exists() );

		$second_id = get_user_option( 'tl_' . self::NS . '_revoke_id', $second['user_id'] );
		$this->assertIsArray( $second_id );
		$this->assertNotSame( $first['grant_id'], $second_id['id'], 'the waiting revoke cannot end the new grant' );
		$this->assertSame( array( $first['grant_id'] => 1 ), $this->waiting_revokes() );
	}

	public function test_no_expiry_timer_support_role_or_login_endpoint_is_left() {
		$timer      = 'trustedlogin/' . self::NS . '/access/revoke';
		$role       = self::NS . '-support';
		$endpoint   = 'tl_' . self::NS . '_endpoint';
		$grant      = $this->grant_access();
		$identifier = get_user_option( 'tl_' . self::NS . '_id', $grant['user_id'] );
		$expiry     = array( $identifier, 'expiry' );
		$this->assertNotFalse( wp_next_scheduled( $timer, $expiry ), 'fixture: the grant has an expiry timer' );
		$this->assertInstanceOf( \WP_Role::class, get_role( $role ), 'fixture: the grant created the support role' );
		$this->assertNotSame( '', (string) get_site_option( $endpoint ), 'fixture: the grant stored the login endpoint' );

		$this->fail_to_extend();

		$this->assertFalse( wp_next_scheduled( $timer, $expiry ) );
		$this->assertFalse( wp_next_scheduled( $timer, array( $identifier ) ) );
		$this->assertNull( get_role( $role ) );
		$this->assertFalse( get_site_option( $endpoint ) );
	}

	/**
	 * The request to TrustedLogin is sealed with the vendor's public key, so it cannot be sent without one.
	 */
	public function test_access_ends_the_same_way_when_the_vendor_key_cannot_be_fetched() {
		$announced = 0;
		add_action(
			'trustedlogin/' . self::NS . '/access/revoked',
			function () use ( &$announced ) {
				++$announced;
			}
		);
		$grant = $this->grant_access();
		$sent  = $this->grant_requests;
		$this->assertTrue( Utils::delete_transient( 'tl_' . self::NS . '_vendor_public_key' ), 'fixture: the stored key must be dropped' );
		$this->key_unreachable = true;

		$result = $this->client->grant_access();

		$this->assertWPError( $result );
		$this->assertSame( $sent, $this->grant_requests, 'TrustedLogin is not asked to extend the grant' );
		$this->assertFalse( SupportUserQuery::is_on_site( $grant['user_id'] ) );
		$this->assertSame( array( $grant['grant_id'] => 1 ), $this->waiting_revokes() );
		$this->assertSame( 1, $announced );
	}

	public function test_a_support_user_the_identifier_lookup_misses_is_still_removed() {
		$grant                         = $this->grant_access();
		$this->hide_users_once_refused = true;

		$this->fail_to_extend();
		$this->assertNotFalse( has_filter( 'users_pre_query', '__return_empty_array' ), 'fixture: user queries must have found nobody' );
		remove_filter( 'users_pre_query', '__return_empty_array' );

		$this->assertFalse( SupportUserQuery::is_on_site( $grant['user_id'] ) );
		$this->assertFalse( get_userdata( $grant['user_id'] ), 'the account is deleted, on a network too' );
		$this->assertSame( array( $grant['grant_id'] => 1 ), $this->waiting_revokes() );
	}

	/**
	 * When WordPress cannot store the new expiry, the extension stops there: TrustedLogin is not asked and nobody is removed.
	 */
	public function test_a_support_user_who_stays_is_not_announced_as_removed() {
		$announced = 0;
		add_action(
			'trustedlogin/' . self::NS . '/access/revoked',
			function () use ( &$announced ) {
				++$announced;
			}
		);
		$grant = $this->grant_access();
		$sent  = $this->grant_requests;
		$ends  = $this->refuse_the_expiry_write( $grant['user_id'] );

		$result = $this->client->grant_access();

		$this->assertWPError( $result );
		$this->assertSame( 'expiration_not_saved', $result->get_error_code() );
		$this->assertSame( $sent, $this->grant_requests, 'TrustedLogin is not asked to extend the grant' );
		$this->assertTrue( SupportUserQuery::is_on_site( $grant['user_id'] ) );
		$this->assertSame( $ends, (int) get_user_option( 'tl_' . self::NS . '_expires', $grant['user_id'] ) );
		$this->assertSame( array(), $this->waiting_revokes() );
		$this->assertSame( 0, $announced );
	}

	public function test_a_waiting_revoke_keeps_its_attempt_count_when_the_support_user_stays() {
		$grant = $this->grant_access();
		$cron  = new Cron( $this->config, new Logging( $this->config ) );
		$this->assertTrue( $cron->queue_saas_revoke_retry( $grant['grant_id'], 3 ) );
		$this->refuse_the_expiry_write( $grant['user_id'] );

		$result = $this->client->grant_access();

		$this->assertWPError( $result );
		$this->assertSame( 'expiration_not_saved', $result->get_error_code() );
		$this->assertTrue( SupportUserQuery::is_on_site( $grant['user_id'] ) );
		$this->assertSame( array( $grant['grant_id'] => 3 ), $this->waiting_revokes() );
	}
}
