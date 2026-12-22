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

	/**
	 * An older Client can renew the grant without taking its lock, while this
	 * request is telling TrustedLogin about the revoke.
	 */
	public function test_expiry_cleanup_keeps_a_grant_renewed_while_trustedlogin_was_being_told() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() - HOUR_IN_SECONDS );

		$option  = 'tl_' . self::NS . '_expires';
		$renewed = time() + WEEK_IN_SECONDS;
		$written = 0;
		add_filter(
			'pre_http_request',
			function ( $preempt ) use ( $user_id, $option, $renewed, &$written ) {
				global $wpdb;

				$where    = array(
					'user_id'  => $user_id,
					'meta_key' => $wpdb->get_blog_prefix() . $option,
				);
				$written += (int) $wpdb->update( $wpdb->usermeta, array( 'meta_value' => $renewed ), $where );

				return $preempt;
			},
			9
		);

		$this->assertFalse( $this->revoker->revoke( $identifier, false, true ) );

		$this->assertSame( 1, $written, 'fixture: the renewal must be written behind the object cache, during the request to TrustedLogin' );
		$this->assertInstanceOf( \WP_User::class, get_userdata( $user_id ) );
		$this->assertSame( $renewed, (int) get_user_option( $option, $user_id ) );
		$this->assertSame( $this->revoked_before, did_action( 'trustedlogin/' . self::NS . '/access/revoked' ), '`access/revoked` must not fire' );
	}

	/**
	 * `revoke_notification_failed` means TrustedLogin will never hear about the revoke.
	 * A request that failed and was saved for retry is still on its way.
	 */
	public function test_a_failed_request_that_is_saved_for_retry_is_not_reported_as_lost() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$secret_id = $this->revoker->get_revoke_id( $user_id );
		$lost      = did_action( 'trustedlogin/' . self::NS . '/revoke_notification_failed' );
		add_filter(
			'pre_http_request',
			function () {
				return new \WP_Error( 'offline', 'offline' );
			},
			11
		);

		$this->assertTrue( $this->revoker->revoke( $identifier ) );

		$this->assertFalse( get_userdata( $user_id ) );
		$this->assertCount( 1, $this->requests );
		$this->assertSame( array( $secret_id => 1 ), get_option( 'tl_' . self::NS . '_pending_saas_revoke' ) );
		$this->assertSame( $lost, did_action( 'trustedlogin/' . self::NS . '/revoke_notification_failed' ) );
		$this->assertSame( $this->revoked_before + 1, did_action( 'trustedlogin/' . self::NS . '/access/revoked' ) );
	}

	/**
	 * Without the site hash there is no grant ID to send, so nothing can be sent or saved.
	 */
	public function test_a_grant_whose_id_cannot_be_built_is_removed_and_reported_as_not_notified() {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		delete_user_option( $user_id, 'tl_' . self::NS . '_site_hash', true );
		$this->assertWPError( $this->revoker->get_revoke_id( $user_id ), 'fixture: the grant ID cannot be built' );
		$lost = array();
		add_action(
			'trustedlogin/' . self::NS . '/revoke_notification_failed',
			function ( $reported_user_id ) use ( &$lost ) {
				$lost[] = $reported_user_id;
			}
		);

		$this->assertTrue( $this->revoker->revoke( $identifier ) );

		$this->assertFalse( get_userdata( $user_id ) );
		$this->assertSame( array(), $this->requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . self::NS . '_pending_saas_revoke' ) );
		$this->assertSame( array( $user_id ), $lost );
	}

	public function test_the_revoked_action_names_the_site_and_the_namespace() {
		list( , $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$reported = array();
		add_action(
			'trustedlogin/' . self::NS . '/access/revoked',
			function ( $data ) use ( &$reported ) {
				$reported[] = $data;
			}
		);

		$this->assertTrue( $this->revoker->revoke( $identifier ) );

		$expected = array(
			'url'    => get_site_url(),
			'ns'     => self::NS,
			'action' => 'revoked',
		);
		$this->assertSame( array( $expected ), $reported );
	}

	/**
	 * A site without WP-Cron has nothing to run a queued notice.
	 */
	public function test_a_revoke_is_sent_at_once_when_wp_cron_is_off_even_if_background_delivery_was_requested() {
		$this->assertTrue( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON, 'fixture: the test suite runs with WP-Cron turned off' );

		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$secret_id = $this->revoker->get_revoke_id( $user_id );
		$cron      = new Cron( $this->config, new Logging( $this->config ) );
		$cron->init();
		add_filter( 'trustedlogin/' . self::NS . '/defer_revoke', '__return_true' );

		$this->assertTrue( $this->revoker->revoke( $identifier ) );

		$this->assert_access_is_revoked( $user_id, $secret_id );
		$this->assertFalse( get_option( 'tl_' . self::NS . '_pending_saas_revoke' ) );
	}

	/**
	 * Client 1.12 and older scheduled the expiry event with one argument.
	 */
	public function test_revoke_clears_the_expiry_event_in_both_formats() {
		list( , $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$hook    = 'trustedlogin/' . self::NS . '/access/revoke';
		$formats = array( array( $identifier ), array( $identifier, 'expiry' ) );
		foreach ( $formats as $args ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, $hook, $args );
			$this->assertNotFalse( wp_next_scheduled( $hook, $args ), 'fixture: the event must be scheduled' );
		}

		$this->assertTrue( $this->revoker->revoke( $identifier ) );

		foreach ( $formats as $args ) {
			$this->assertFalse( wp_next_scheduled( $hook, $args ), count( $args ) . '-argument event' );
		}
	}

	/**
	 * The stored ID becomes part of the request path.
	 *
	 * @dataProvider provide_malformed_grant_ids
	 *
	 * @param string $malformed Stored value that is not 32 lowercase hex characters.
	 */
	public function test_a_stored_grant_id_that_is_not_32_hex_characters_is_ignored( $malformed ) {
		list( $user_id ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$option  = 'tl_' . self::NS . '_revoke_id';
		$derived = $this->revoker->get_revoke_id( $user_id );
		$stored  = array(
			'site' => get_site_url(),
			'id'   => str_repeat( 'a', 32 ),
		);
		update_user_option( $user_id, $option, $stored );
		$this->assertSame( $stored['id'], $this->revoker->get_revoke_id( $user_id ), 'fixture: a well-formed stored ID is used' );
		$this->assertNotSame( $stored['id'], $derived );

		$stored['id'] = $malformed;
		update_user_option( $user_id, $option, $stored );

		$this->assertSame( $derived, $this->revoker->get_revoke_id( $user_id ) );
	}

	public function provide_malformed_grant_ids() {
		$hex = str_repeat( 'a', 32 );

		return array(
			'characters before' => array( '../' . $hex ),
			'characters after'  => array( $hex . '/verify-identifier' ),
			'trailing newline'  => array( $hex . "\n" ),
			'too short'         => array( substr( $hex, 1 ) ),
			'uppercase'         => array( strtoupper( $hex ) ),
		);
	}
}
