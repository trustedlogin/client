<?php
/**
 * Integration tests for when Revoker::revoke() removes support access and when it keeps it.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use TrustedLogin\Tests\Helpers\SupportUserFixtureTrait;
use WP_UnitTestCase;

require_once __DIR__ . '/Helpers/SupportUserFixtureTrait.php';

class TrustedLoginRevokerTest extends WP_UnitTestCase {

	use SupportUserFixtureTrait;

	const NS = 'revoker-vendor';

	/** @var Config */
	private $config;

	/** @var Revoker */
	private $revoker;

	/** @var \ArrayObject Requests sent to TrustedLogin, as "METHOD url". */
	private $requests;

	/** @var int Times `access/revoked` had fired when the test started. */
	private $revoked_before;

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
					'title'       => 'Revoker Vendor',
					'email'       => 'support@revoker-vendor.example.test',
					'website'     => 'https://revoker-vendor.example.test',
					'support_url' => 'https://revoker-vendor.example.test/support/',
				),
			)
		);

		$this->revoker  = new Revoker( $this->config, new Logging( $this->config ) );
		$this->requests = new \ArrayObject();
		$requests       = $this->requests;

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $requests ) {
				$requests[] = $args['method'] . ' ' . $url;

				return array(
					'response' => array(
						'code'    => 204,
						'message' => 'No Content',
					),
					'body'     => '',
					'headers'  => array(),
					'cookies'  => array(),
					'filename' => null,
				);
			},
			10,
			3
		);

		add_filter( 'trustedlogin/' . self::NS . '/meets_ssl_requirement', '__return_true' );

		$this->revoked_before = did_action( 'trustedlogin/' . self::NS . '/access/revoked' );
	}

	/**
	 * Asserts that a revoke call neither removed the support user nor told TrustedLogin.
	 *
	 * @param int    $user_id    Support user.
	 * @param string $identifier The user's identifier hash.
	 */
	private function assert_access_is_unchanged( $user_id, $identifier ) {
		$support_user = new SupportUser( $this->config, new Logging( $this->config ) );
		$found        = $support_user->get( $identifier );

		$this->assertInstanceOf( \WP_User::class, $found, 'the support user must still be found by its identifier' );
		$this->assertSame( $user_id, $found->ID );
		$this->assertSame( array(), $this->requests->getArrayCopy(), 'TrustedLogin must not be sent a revoke that did not happen' );
		$this->assertFalse( get_option( 'tl_' . self::NS . '_pending_saas_revoke' ), 'no revoke may be left pending' );
		$this->assertSame( $this->revoked_before, did_action( 'trustedlogin/' . self::NS . '/access/revoked' ), '`access/revoked` must not fire' );
	}

	/**
	 * Asserts that a revoke call removed the support user and sent one DELETE for the grant.
	 *
	 * @param int    $user_id   Support user.
	 * @param string $secret_id Grant ID.
	 */
	private function assert_access_is_revoked( $user_id, $secret_id ) {
		$this->assertFalse( get_userdata( $user_id ), 'the support user must be deleted' );
		$this->assertCount( 1, $this->requests );
		$this->assertStringStartsWith( 'DELETE ', $this->requests[0] );
		$this->assertStringEndsWith( '/sites/' . $secret_id, $this->requests[0] );
		$this->assertSame( $this->revoked_before + 1, did_action( 'trustedlogin/' . self::NS . '/access/revoked' ) );
	}

	/**
	 * An extension holds the grant's lock while it talks to TrustedLogin. A revoke
	 * that arrives in that window returns an error the customer can retry.
	 */
	public function test_revoke_is_refused_while_the_grant_is_being_changed_and_works_afterwards() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$secret_id = $this->revoker->get_revoke_id( $user_id );
		$this->assertIsString( $secret_id );

		$lock = RevokeLock::acquire( self::NS, $secret_id );
		$this->assertNotNull( $lock, 'fixture: the grant lock must be free before the test takes it' );

		$refused = $this->revoker->revoke( $identifier );

		$this->assertWPError( $refused );
		$this->assertSame( 'revoke_in_progress', $refused->get_error_code() );
		$this->assert_access_is_unchanged( $user_id, $identifier );

		unset( $lock );

		$this->assertTrue( $this->revoker->revoke( $identifier ) );
		$this->assert_access_is_revoked( $user_id, $secret_id );
	}

	/**
	 * A lock on one grant must not block the revoke of another.
	 */
	public function test_revoke_is_not_blocked_by_a_change_to_a_different_grant() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$secret_id = $this->revoker->get_revoke_id( $user_id );
		$other     = RevokeLock::acquire( self::NS, str_repeat( 'c', 32 ) );
		$this->assertNotNull( $other );

		$this->assertTrue( $this->revoker->revoke( $identifier ) );
		$this->assert_access_is_revoked( $user_id, $secret_id );
	}

	public function test_revoke_of_an_unknown_identifier_returns_false_and_changes_nothing() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$this->assertFalse( $this->revoker->revoke( md5( 'matches no support user' ) ) );
		$this->assert_access_is_unchanged( $user_id, $identifier );
	}

	/**
	 * Expiry cleanup passes $expiry_only. A grant that has not expired is kept,
	 * and TrustedLogin keeps its copy too.
	 */
	public function test_expiry_cleanup_keeps_a_grant_that_has_not_expired() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$this->assertFalse( $this->revoker->revoke( $identifier, false, true ) );
		$this->assert_access_is_unchanged( $user_id, $identifier );

		// Keeping the grant must not leave it locked.
		$this->assertTrue( $this->revoker->revoke( $identifier ) );
		$this->assertFalse( get_userdata( $user_id ) );
	}

	/**
	 * Another request can extend the grant after this request has read the old
	 * expiry. Cleanup reads the stored value again once it holds the grant lock.
	 */
	public function test_expiry_cleanup_reads_the_stored_expiry_instead_of_a_cached_one() {
		global $wpdb;

		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() - HOUR_IN_SECONDS );

		$option  = 'tl_' . self::NS . '_expires';
		$expired = (int) get_user_option( $option, $user_id );
		$this->assertLessThan( time(), $expired, 'fixture: this request has cached an expiry in the past' );

		$renewed = time() + WEEK_IN_SECONDS;
		$updated = $wpdb->update(
			$wpdb->usermeta,
			array( 'meta_value' => $renewed ),
			array(
				'user_id'  => $user_id,
				'meta_key' => $wpdb->get_blog_prefix() . $option,
			)
		);
		$this->assertSame( 1, $updated, 'fixture: the renewal must be written behind the object cache. ' . $wpdb->last_error );
		$this->assertSame( $expired, (int) get_user_option( $option, $user_id ), 'fixture: the cached expiry must still be the old one' );

		$this->assertFalse( $this->revoker->revoke( $identifier, false, true ) );
		$this->assert_access_is_unchanged( $user_id, $identifier );
		$this->assertSame( $renewed, (int) get_user_option( $option, $user_id ) );
	}

	/**
	 * Without a renewal, expiry cleanup removes access and tells TrustedLogin.
	 */
	public function test_expiry_cleanup_removes_a_grant_that_has_expired() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() - HOUR_IN_SECONDS );

		$secret_id = $this->revoker->get_revoke_id( $user_id );

		$this->assertTrue( $this->revoker->revoke( $identifier, false, true ) );
		$this->assert_access_is_revoked( $user_id, $secret_id );
	}
}
