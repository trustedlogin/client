<?php
/**
 * Class TrustedLoginCronTest
 *
 * Pins Cron::schedule, Cron::reschedule, and the new SaaS-revoke retry
 * mechanism (queue_saas_revoke_retry + retry_saas_revoke).
 *
 * The "expired event fires → user deleted" path lives in
 * tests/e2e/tests/cron-expiration.spec.ts because it requires a real
 * `wp cron event run --due-now` cycle to validate the wp-cron wiring
 * end-to-end. Everything else — the WP-Cron API integration, queue
 * shape, backoff math, retry-cap behaviour — sits here.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class TrustedLoginCronTest extends WP_UnitTestCase {

	/** @var Config */
	private $config;

	/** @var Logging */
	private $logging;

	/** @var Cron */
	private $cron;

	/** @var string */
	private $ns;

	/** @var string */
	private $hook_name;

	/** @var string */
	private $retry_hook_name;

	public function setUp(): void {
		parent::setUp();
		unset( $GLOBALS['trustedlogin_admin_recovery_attempted'] );

		$settings = array(
			'role'    => 'editor',
			'auth'    => array( 'api_key' => '9946ca31be6aa948' ),
			'decay'   => WEEK_IN_SECONDS,
			'vendor'  => array(
				'namespace'   => 'gravityview',
				'title'       => 'GravityView',
				'email'       => 'support@gravityview.co',
				'website'     => 'https://gravityview.co',
				'support_url' => 'https://gravityview.co/support/',
				'logo_url'    => '',
			),
		);

		$this->config          = new Config( $settings );
		$this->logging         = new Logging( $this->config );
		$this->cron            = new Cron( $this->config, $this->logging );
		$this->ns              = $this->config->ns();
		$this->hook_name       = 'trustedlogin/' . $this->ns . '/access/revoke';
		$this->retry_hook_name = 'trustedlogin/' . $this->ns . '/site/retry_revoke';
	}

	public function tearDown(): void {
		// Drop any TL-namespaced cron events so transactions don't carry
		// scheduled state into the next test.
		$cron = (array) get_option( 'cron', array() );
		foreach ( $cron as $ts => $hooks ) {
			if ( ! is_array( $hooks ) ) {
				continue;
			}
			foreach ( array_keys( $hooks ) as $hook ) {
				if ( 0 === strpos( (string) $hook, 'trustedlogin/' ) ) {
					unset( $cron[ $ts ][ $hook ] );
				}
			}
			if ( empty( $cron[ $ts ] ) ) {
				unset( $cron[ $ts ] );
			}
		}
		update_option( 'cron', $cron );

		delete_option( 'tl_' . $this->ns . '_pending_saas_revoke' );

		unset( $GLOBALS['trustedlogin_admin_recovery_attempted'], $GLOBALS['trustedlogin_retry_runs'][ $this->retry_hook_name ] );
		parent::tearDown();
	}

	// -----------------------------------------------------------------
	//  schedule + reschedule
	// -----------------------------------------------------------------

	/**
	 * @covers \TrustedLogin\Cron::schedule()
	 *
	 * Cron::schedule hashes the input identifier before passing it to
	 * wp_schedule_single_event, so wp_next_scheduled with the SAME hash
	 * input must locate the event.
	 */
	public function test_schedule_registers_single_event_keyed_by_hashed_identifier() {
		$identifier = 'schedule-test-' . str_repeat( 'a', 32 );
		$ts         = time() + 3600;

		$this->cron->schedule( $ts, $identifier );

		$hashed = Encryption::hash( $identifier );
		$this->assertSame(
			$ts,
			wp_next_scheduled( $this->hook_name, array( $hashed, 'expiry' ) ),
			'event must be queued under the hashed-identifier args at the requested timestamp'
		);
	}

	/**
	 * @covers \TrustedLogin\Cron::reschedule()
	 *
	 * reschedule(ts, id) drops the existing schedule and re-creates at
	 * the new timestamp.
	 */
	public function test_reschedule_advances_the_existing_event_timestamp() {
		$identifier = 'reschedule-test-' . str_repeat( 'b', 32 );
		$first      = time() + 1800;
		$this->cron->schedule( $first, $identifier );

		$second = time() + 5400;
		$this->cron->reschedule( $second, $identifier );

		$hashed = Encryption::hash( $identifier );
		$this->assertSame(
			$second,
			wp_next_scheduled( $this->hook_name, array( $hashed, 'expiry' ) ),
			'rescheduled event must reflect the new timestamp'
		);
	}

	// -----------------------------------------------------------------
	//  queue_saas_revoke_retry — option write + cron schedule
	// -----------------------------------------------------------------

	/**
	 * @covers \TrustedLogin\Cron::queue_saas_revoke_retry()
	 */
	public function test_queue_saas_revoke_retry_writes_option_and_schedules_event() {
		$secret_id = 'deadbeefdeadbeefdeadbeefdeadbeef';
		$queued    = $this->cron->queue_saas_revoke_retry( $secret_id );

		$this->assertTrue( $queued );

		$queue = get_option( 'tl_' . $this->ns . '_pending_saas_revoke', array() );
		$this->assertIsArray( $queue );
		$this->assertArrayHasKey( $secret_id, $queue );
		$this->assertSame( 1, $queue[ $secret_id ], 'first attempt counter is 1' );

		$this->assertNotFalse(
			wp_next_scheduled( $this->retry_hook_name ),
			'retry cron event should be scheduled'
		);
	}

	/**
	 * @covers \TrustedLogin\Cron::queue_saas_revoke_retry()
	 *
	 * Empty/non-string input is a no-op (returns false). Defensive
	 * input handling, so bad data from a caller can't poison the queue.
	 */
	public function test_queue_saas_revoke_retry_rejects_empty_or_non_string() {
		$this->assertFalse( $this->cron->queue_saas_revoke_retry( '' ) );
		$this->assertFalse( $this->cron->queue_saas_revoke_retry( null ) ); // @phpstan-ignore-line
		$this->assertFalse( $this->cron->queue_saas_revoke_retry( 12345 ) ); // @phpstan-ignore-line

		$this->assertEmpty(
			get_option( 'tl_' . $this->ns . '_pending_saas_revoke', array() ),
			'invalid input must not write the queue option'
		);
	}

	public function test_new_revokes_run_in_the_background_without_advancing_existing_retries() {
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		$this->cron->init();
		$this->cron->queue_saas_revoke_retry( 'older', 3 );
		$retry_time = wp_next_scheduled( $this->retry_hook_name );
		$requests   = array();
		$cron       = $this->cron;
		$record     = function ( $response, $args, $url ) use ( &$requests, $cron ) {
			$requests[] = $args['method'] . ' ' . basename( $url );
			if ( 'first' === basename( $url ) ) {
				$cron->queue_saas_revoke( 'during-request' );
				return new \WP_Error( 'offline', 'offline' );
			}
			return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
		};
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter( 'pre_http_request', $record, 9, 3 );

		$this->assertTrue( $cron->queue_saas_revoke( 'first' ) );
		$this->assertTrue( $cron->queue_saas_revoke( 'second' ) );
		$this->assertSame( array(), $requests );
		$args = array( 'initial' );
		$due  = wp_next_scheduled( $this->retry_hook_name, $args );
		$this->assertNotFalse( $due );
		$this->assertLessThanOrEqual( time(), $due );
		wp_unschedule_event( $due, $this->retry_hook_name, $args );
		do_action( $this->retry_hook_name, 'initial' );

		$this->assertSame( array( 'DELETE first', 'DELETE second' ), $requests );
		$this->assertSame( array( 'older' => 3, 'first' => 1, 'during-request' => 0 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertSame( $retry_time, wp_next_scheduled( $this->retry_hook_name ) );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name, $args ) );
	}

	/**
	 * A grant can be revoked again while its first notification is still being retried.
	 */
	public function test_a_repeated_revoke_keeps_the_pending_retry_count_and_timer() {
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'known', 3 ) );
		$retry_time = wp_next_scheduled( $this->retry_hook_name );
		$this->assertNotFalse( $retry_time );

		$added = true;
		$this->assertTrue( $this->cron->queue_saas_revoke( 'known', true, $added ), 'the pending retry already covers the request' );
		$this->assertFalse( $added );
		$this->assertSame( array( 'known' => 3 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertSame( $retry_time, wp_next_scheduled( $this->retry_hook_name ) );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ), 'a retry in backoff must not be sent again as a first attempt' );
	}

	private function record_admin_recovery_requests( $response = null ) {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		$this->cron->init();
		return $this->record_revoke_requests( $response );
	}

	private function record_revoke_requests( $response = null ) {
		if ( null === $response ) {
			$response = array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
		}

		$requests = new \ArrayObject();
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $requests, $response ) {
				$this->assertSame( 'DELETE', $args['method'] );
				$requests[] = array( basename( $url ), $args['timeout'] );
				return $response;
			},
			9,
			3
		);
		return $requests;
	}

	public function test_admin_fallback_delivers_a_notification_when_cron_is_overdue() {
		$requests = $this->record_admin_recovery_requests();
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		$this->assertTrue( $this->cron->queue_saas_revoke( 'pending' ) );

		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'pending', 3 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ) );
	}

	public function test_admin_recovers_a_consumed_event_while_core_cron_is_running() {
		$requests = $this->record_admin_recovery_requests();
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Cron::RECONCILE_HOOK );
		$this->assertTrue( $this->cron->queue_saas_revoke( 'pending' ) );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertCount( 0, $requests );
		$this->assertSame( array( 'pending' => 0 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );

		wp_clear_scheduled_hook( $this->retry_hook_name, array( 'initial' ) );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'pending', 3 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_admin_recovery_makes_one_short_request_and_preserves_the_backlog() {
		$requests = $this->record_admin_recovery_requests( new \WP_Error( 'offline', 'offline' ) );
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		update_option( $key, array( 'retry' => 2, 'first' => 0, 'second' => 0 ) );

		$this->cron->maybe_reconcile_without_core_event();
		$another = new Cron( $this->config, $this->logging );
		$another->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'first', 3 ) ), $requests->getArrayCopy() );
		$queue = get_option( $key );
		$this->assertSame( 1, $queue['first'] );
		$this->assertSame( 0, $queue['second'] );
		$this->assertSame( 2, $queue['retry'] );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ) );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name ) );
	}

	public function test_admin_recovery_keeps_unscheduled_work_and_gives_other_retries_a_turn() {
		$requests = $this->record_admin_recovery_requests( new \WP_Error( 'offline', 'offline' ) );
		add_filter( 'pre_schedule_event', '__return_false' );
		$this->assertTrue( $this->cron->queue_saas_revoke( 'new', true ) );
		$this->cron->queue_saas_revoke_retry( 'older', 2 );
		$this->cron->queue_saas_revoke_retry( 'waiting', 1 );
		for ( $page = 0; $page < 3; ++$page ) {
			unset( $GLOBALS['trustedlogin_admin_recovery_attempted'] );
			$this->cron->maybe_reconcile_without_core_event();
			$this->assertCount( $page + 1, $requests );
		}
		$this->assertSame( array( array( 'new', 3 ), array( 'older', 3 ), array( 'waiting', 3 ) ), $requests->getArrayCopy() );
		$this->assertSame( array( 'new' => 1, 'older' => 3, 'waiting' => 2 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_admin_retry_leaves_unattempted_counts_alone_and_cron_can_finish() {
		$requests = $this->record_admin_recovery_requests();
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		update_option( $key, array( 'one' => 2, 'two' => 3, 'three' => 4 ) );

		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'one', 3 ) ), $requests->getArrayCopy() );
		$this->assertSame( array( 'two' => 3, 'three' => 4 ), get_option( $key ) );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name ) );

		wp_clear_scheduled_hook( $this->retry_hook_name );
		do_action( $this->retry_hook_name );
		$this->assertSame( array( array( 'one', 3 ), array( 'two', 15 ), array( 'three', 15 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_delivery_waits_for_https_without_using_up_retries() {
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$requests = $this->record_admin_recovery_requests();
		$filter   = 'trustedlogin/' . $this->ns . '/meets_ssl_requirement';
		add_filter( $filter, '__return_false', 20 );
		$queue = array( 'last-chance' => Cron::MAX_SAAS_REVOKE_RETRIES, 'unsent' => 0 );
		update_option( $key, $queue, false );

		$this->cron->retry_saas_revoke();
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertCount( 0, $requests );
		$this->assertSame( $queue, get_option( $key ) );

		remove_filter( $filter, '__return_false', 20 );
		$this->cron->retry_saas_revoke( 'initial' );
		$this->cron->retry_saas_revoke();
		$this->assertCount( 2, $requests );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_delivery_two_clients_on_the_same_hook_cannot_spend_two_retries() {
		$requests = $this->record_admin_recovery_requests( new \WP_Error( 'offline', 'offline' ) );
		$other    = new Cron( $this->config, $this->logging );
		$other->init();
		$this->cron->queue_saas_revoke_retry( 'shared', 4 );
		wp_clear_scheduled_hook( $this->retry_hook_name );
		do_action( $this->retry_hook_name );
		$this->assertCount( 1, $requests );
		$this->assertSame( array( 'shared' => 5 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertGreaterThan( time(), wp_next_scheduled( $this->retry_hook_name ) );

		wp_clear_scheduled_hook( $this->retry_hook_name );
		do_action( $this->retry_hook_name );
		$this->assertCount( 2, $requests );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_delivery_preserves_another_sites_queue_during_a_blog_switch() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$other    = self::factory()->blog->create();
		$original = get_current_blog_id();
		$requests = $this->record_admin_recovery_requests();
		$this->cron->queue_saas_revoke_retry( 'main' );
		add_filter(
			'pre_http_request',
			function ( $response ) use ( $other ) {
				switch_to_blog( $other );
				try {
					$this->cron->queue_saas_revoke_retry( 'other', 3 );
				} finally {
					restore_current_blog();
				}
				return $response;
			},
			10
		);

		$this->cron->retry_saas_revoke();
		$this->assertCount( 1, $requests );
		$this->assertSame( $original, get_current_blog_id() );
		$this->assertFalse( get_option( $key ) );
		$this->assertSame( array( 'other' => 3 ), get_blog_option( $other, $key ) );
	}

	public function test_overlap_preserves_a_notification_saved_outside_the_current_object_cache() {
		global $wpdb;
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		$this->cron->queue_saas_revoke_retry( 'first' );
		$requests = $this->record_admin_recovery_requests();
		add_filter(
			'pre_http_request',
			function ( $response ) use ( $key, $wpdb ) {
				// Another PHP process commits a new notification during the DELETE.
				$queue = array( 'first' => 1, 'second' => 0 );
				$rows  = $wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $queue ) ), array( 'option_name' => $key ) );
				$this->assertSame( 1, $rows, $wpdb->last_error );
				return $response;
			},
			10
		);

		$this->cron->retry_saas_revoke();
		$this->assertCount( 1, $requests );
		wp_cache_delete( $key, 'options' );
		$this->assertSame( array( 'second' => 0 ), get_option( $key ) );
	}

	public function test_overlap_does_not_restore_a_revoke_another_sender_completed() {
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		$requests = $this->record_admin_recovery_requests( new \WP_Error( 'offline', 'offline' ) );
		update_option( $key, array( 'first' => 1 ), false );
		add_filter(
			'pre_http_request',
			function ( $response ) use ( $key ) {
				delete_option( $key );
				return $response;
			},
			10
		);

		$this->cron->maybe_reconcile_without_core_event();
		$this->assertCount( 1, $requests );
		$this->assertFalse( get_option( $key ) );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name ) );
	}

	public function test_locks_are_per_grant_and_a_stale_owner_cannot_release_a_new_lease() {
		global $wpdb;
		$first = RevokeLock::acquire( $this->ns, 'first' );
		$this->assertNotNull( $first );
		$this->assertNull( RevokeLock::acquire( $this->ns, 'first' ) );
		$this->assertNotNull( RevokeLock::acquire( $this->ns, 'second' ) );
		$this->assertNotNull( RevokeLock::acquire( 'another', 'first' ) );

		$name = 'tl_lock_' . md5( $this->ns . ':first' );
		$this->assertSame( 1, $wpdb->update( $wpdb->options, array( 'option_value' => '1:expired' ), array( 'option_name' => $name ) ), $wpdb->last_error );
		$replacement = RevokeLock::acquire( $this->ns, 'first' );
		$this->assertNotNull( $replacement );
		unset( $first );
		$this->assertNull( RevokeLock::acquire( $this->ns, 'first' ) );
		unset( $replacement );
		$this->assertNotNull( RevokeLock::acquire( $this->ns, 'first' ) );
	}

	public function test_batch_skips_a_later_notice_cancelled_during_the_first_delete() {
		$requests = $this->record_revoke_requests();
		$queue = new RevokeQueue( $this->ns );
		$this->cron->queue_saas_revoke_retry( 'first' );
		$this->cron->queue_saas_revoke_retry( 'extended' );
		add_filter( 'pre_http_request', function ( $response ) use ( $queue ) {
			$this->assertTrue( $queue->cancel( 'extended' ) );
			return $response;
		}, 10 );

		$this->cron->retry_saas_revoke();
		$this->assertSame( array( array( 'first', 15 ) ), $requests->getArrayCopy() );
		$this->assertSame( array(), $queue->read( true ) );
	}

	public function test_busy_grant_stays_queued_while_other_grants_are_delivered() {
		$requests = $this->record_revoke_requests();
		$lock = RevokeLock::acquire( $this->ns, 'busy' );
		$this->assertNotNull( $lock );
		$this->cron->queue_saas_revoke_retry( 'busy' );
		$this->cron->queue_saas_revoke_retry( 'other' );
		$this->cron->retry_saas_revoke();
		$this->assertSame( array( array( 'other', 15 ) ), $requests->getArrayCopy() );
		$this->assertSame( array( 'busy' => 1 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		unset( $lock );
		$this->cron->retry_saas_revoke();
		$this->assertSame( array( array( 'other', 15 ), array( 'busy', 15 ) ), $requests->getArrayCopy() );
	}

	public function test_enqueue_preserves_a_commit_after_a_cached_empty_read() {
		global $wpdb;
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		$queue = new RevokeQueue( $this->ns );
		$this->assertSame( array(), $queue->read() );
		$row = array( 'option_name' => $key, 'option_value' => maybe_serialize( array( 'first' => 2 ) ), 'autoload' => 'no' );
		$this->assertSame( 1, $wpdb->insert( $wpdb->options, $row ), $wpdb->last_error );

		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'second' ) );
		$this->assertSame( array( 'first' => 2, 'second' => 1 ), $queue->read( true ) );
	}

	public function test_an_overlapping_write_is_never_acknowledged_and_lost() {
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		$nested = null;
		$write = function ( $value ) use ( &$nested, &$write, $key ) {
			remove_filter( 'pre_update_option_' . $key, $write );
			$nested = $this->cron->queue_saas_revoke_retry( 'second' );
			return $value;
		};
		add_filter( 'pre_update_option_' . $key, $write );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'first' ) );
		$this->assertNotNull( $nested );
		if ( ! $nested ) {
			$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'second' ) );
		}
		$this->assertEquals( array( 'first' => 1, 'second' => 1 ), get_option( $key ) );
	}

	public function test_refused_retry_write_does_not_claim_success_or_schedule_empty_work() {
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		add_filter( 'pre_update_option_' . $key, '__return_false' );
		add_filter( 'pre_update_option_' . $key . '_fallback', '__return_false' );
		$this->assertFalse( $this->cron->queue_saas_revoke_retry( 'failed' ) );
		$this->assertFalse( get_option( $key ) );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name ) );
	}

	public function test_cancel_checks_a_refused_delete_and_suppresses_a_late_revoke() {
		global $wpdb;
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$queue    = new RevokeQueue( $this->ns );
		$requests = $this->record_revoke_requests();
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'extended' ) );
		$refuse = function ( $sql ) use ( $wpdb, $key ) {
			$delete = 0 === strpos( $sql, 'DELETE FROM ' ) && false !== strpos( $sql, $wpdb->options );
			return $delete && false !== strpos( $sql, "'" . $key . "'" ) ? 'SELECT 1' : $sql;
		};
		add_filter( 'query', $refuse );
		try {
			$this->assertFalse( $queue->cancel( 'extended' ) );
			$this->assertTrue( $queue->cancel( 'extended', true ) );
			$this->assertSame( array( 'extended' => 1 ), get_option( $key ) );
			$this->assertSame( array(), $queue->read( true ) );
			$this->cron->retry_saas_revoke();
			$this->assertCount( 0, $requests );
		} finally {
			remove_filter( 'query', $refuse );
		}
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'new' ) );
		$this->assertFalse( get_option( $key . '_fallback' ) );
		$this->cron->retry_saas_revoke();
		$this->assertSame( array( array( 'new', 15 ) ), $requests->getArrayCopy() );
	}

	public function test_due_backlog_can_continue_on_the_next_page_after_a_success() {
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$requests = $this->record_admin_recovery_requests();
		update_option( $key, array( 'first' => 1, 'second' => 5 ), false );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( 'second' => 5 ), get_option( $key ) );
		$this->assertCount( 1, $requests );

		unset( $GLOBALS['trustedlogin_admin_recovery_attempted'] );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'first', 3 ), array( 'second', 3 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_recovery_respects_a_running_cron_and_resumes_after_it_finishes() {
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$requests = $this->record_admin_recovery_requests();
		update_option( $key, array( 'pending' => 0 ), false );
		set_transient( 'doing_cron', microtime( true ), MINUTE_IN_SECONDS );
		$this->cron->maybe_reconcile_without_core_event();
		delete_transient( 'doing_cron' );
		$this->assertCount( 0, $requests );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertCount( 1, $requests );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_admin_fallback_retries_overdue_notifications_only() {
		$requests = $this->record_admin_recovery_requests();
		$this->cron->queue_saas_revoke_retry( 'failed' );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertCount( 0, $requests );
		$this->assertSame( array( 'failed' => 1 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );

		Utils::delete_transient( sprintf( Cron::RECONCILE_FALLBACK_TRANSIENT, $this->ns ) );
		wp_clear_scheduled_hook( $this->retry_hook_name );
		wp_schedule_single_event( time() - 30, $this->retry_hook_name );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'failed', 3 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_recovery_accepts_its_own_failed_loopback_but_only_once() {
		$requests = $this->record_admin_recovery_requests();
		$this->assertTrue( $this->cron->queue_saas_revoke( 'first', true ) );
		$this->assertTrue( $this->cron->queue_saas_revoke( 'second', true ) );
		$lock = sprintf( '%.22F', microtime( true ) );
		set_transient( 'doing_cron', $lock );
		apply_filters( 'cron_request', array( 'url' => site_url( 'wp-cron.php' ), 'key' => $lock, 'args' => array() ), $lock );
		$this->cron->maybe_reconcile_without_core_event();
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'first', 3 ) ), $requests->getArrayCopy() );
		$this->assertSame( $lock, get_transient( 'doing_cron' ) );
		delete_transient( 'doing_cron' );
	}

	public function test_healthy_admin_page_does_not_query_an_empty_queue() {
		global $wpdb;
		$this->record_admin_recovery_requests();
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Cron::RECONCILE_HOOK );
		wp_cache_delete( 'notoptions', 'options' );
		wp_next_scheduled( Cron::RECONCILE_HOOK );
		$before = $wpdb->num_queries;
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_hourly_cleanup_recovers_a_lost_retry_without_advancing_backoff() {
		$requests = $this->record_revoke_requests();
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'missed', 2 ) );
		$this->cron->reconcile();
		$this->assertCount( 0, $requests );
		wp_clear_scheduled_hook( $this->retry_hook_name );
		$this->cron->reconcile();
		$this->assertSame( array( array( 'missed', 15 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_first_eligible_listener_handles_the_batch() {
		$requests = $this->record_admin_recovery_requests();
		$another  = new Cron( $this->config, $this->logging );
		$another->init();
		$this->cron->queue_saas_revoke_retry( 'shared' );
		$checks = 0;
		add_filter(
			'trustedlogin/' . $this->ns . '/meets_ssl_requirement',
			function () use ( &$checks ) {
				return ++$checks > 1;
			},
			20
		);
		do_action( $this->retry_hook_name );
		$this->assertCount( 1, $requests );
	}

	public function test_reschedule_replaces_a_legacy_timer_and_accepts_a_shifted_event() {
		$identifier = str_repeat( 'x', 32 );
		$hash       = Encryption::hash( $identifier );
		$expires    = time() + DAY_IN_SECONDS;
		wp_schedule_single_event( time() + 100, $this->hook_name, array( $hash ) );
		add_filter(
			'schedule_event',
			function ( $event ) {
				$event->timestamp += 30;
				return $event;
			}
		);
		$this->assertTrue( $this->cron->reschedule( $expires, $identifier ) );
		$this->assertFalse( wp_next_scheduled( $this->hook_name, array( $hash ) ) );
		$this->assertSame( $expires + 30, wp_next_scheduled( $this->hook_name, array( $hash, 'expiry' ) ) );
	}

	public function test_a_registered_cron_hook_alone_does_not_defer_delivery() {
		$this->cron->init();
		$this->assertFalse( $this->cron->queue_saas_revoke( 'immediate' ) );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_hourly_cleanup_recovers_a_missed_initial_revoke() {
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		$this->cron->init();
		$this->assertTrue( $this->cron->queue_saas_revoke( 'missed' ) );
		wp_clear_scheduled_hook( $this->retry_hook_name, array( 'initial' ) );
		add_filter( 'wp_doing_cron', '__return_true' );
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function () {
				return new \WP_Error( 'offline', 'offline' );
			}
		);

		$this->cron->reconcile();

		$this->assertSame( array( 'missed' => 1 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertGreaterThan( time(), wp_next_scheduled( $this->retry_hook_name ) );
	}

	public function test_new_revoke_falls_back_when_scheduling_is_rejected() {
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		$this->cron->init();
		add_filter( 'pre_schedule_event', '__return_false' );
		$this->assertFalse( $this->cron->queue_saas_revoke( 'first' ) );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	// -----------------------------------------------------------------
	//  retry_saas_revoke
	// -----------------------------------------------------------------

	public function test_only_a_confirmed_expiry_stops_revoke_retries() {
		$responses = array(
			'expired' => array( 404, '{"error":"Site not found","message":"Site not found","code":"grant_expired"}' ),
			'unknown' => array( 404, '{"error":"Site not found","message":"Site not found"}' ),
			'html'    => array( 404, '<html>Not found</html>' ),
			'failure' => array( 503, '{"code":"grant_expired"}' ),
		);
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( $responses ) {
				$this->assertSame( 'DELETE', $args['method'] );
				list( $status, $body ) = $responses[ basename( $url ) ];
				return array( 'response' => array( 'code' => $status, 'message' => 'Error' ), 'headers' => array(), 'body' => $body );
			},
			9,
			3
		);

		foreach ( array_keys( $responses ) as $id ) {
			$this->cron->queue_saas_revoke_retry( $id );
		}
		$this->cron->retry_saas_revoke();
		$this->assertSame(
			array( 'unknown' => 2, 'html' => 2, 'failure' => 2 ),
			get_option( 'tl_' . $this->ns . '_pending_saas_revoke' )
		);
	}

	/**
	 * @covers \TrustedLogin\Cron::retry_saas_revoke()
	 *
	 * On success, the queued secret_id is removed and the queue option
	 * is dropped (or left empty).
	 */
	public function test_retry_saas_revoke_drains_queue_on_success() {
		$requests = $this->record_revoke_requests();
		$this->cron->queue_saas_revoke_retry( 'success' );
		$this->cron->retry_saas_revoke();

		$this->assertSame( array( array( 'success', 15 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_retry_saas_revoke_drops_after_max_retries() {
		$requests = $this->record_revoke_requests( array( 'response' => array( 'code' => 500 ), 'headers' => array(), 'body' => '' ) );
		$this->cron->queue_saas_revoke_retry( 'last-try', Cron::MAX_SAAS_REVOKE_RETRIES );
		$this->cron->retry_saas_revoke();

		$this->assertSame( array( array( 'last-try', 15 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	/**
	 * The wait is five minutes for each attempt already made, up to one hour.
	 */
	public function test_a_retry_waits_five_minutes_per_attempt_up_to_one_hour() {
		$waits = array(
			1  => 5 * MINUTE_IN_SECONDS,
			3  => 15 * MINUTE_IN_SECONDS,
			20 => HOUR_IN_SECONDS,
		);

		foreach ( $waits as $attempt => $wait ) {
			wp_clear_scheduled_hook( $this->retry_hook_name );
			$before = time();
			$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'attempt-' . $attempt, $attempt ) );
			$after = time();
			$next  = wp_next_scheduled( $this->retry_hook_name );

			$this->assertGreaterThanOrEqual( $before + $wait, $next, "attempt {$attempt}" );
			$this->assertLessThanOrEqual( $after + $wait, $next, "attempt {$attempt}" );
		}
	}

	/**
	 * A batch can end on a success while an earlier notice in it failed.
	 */
	public function test_a_batch_schedules_the_next_try_after_the_wait_of_the_notice_that_failed() {
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) {
				$code = 'fails' === basename( $url ) ? 500 : 204;
				return array( 'response' => array( 'code' => $code ), 'headers' => array(), 'body' => '' );
			},
			9,
			3
		);
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'fails', 2 ) );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'works' ) );
		wp_clear_scheduled_hook( $this->retry_hook_name );

		$before = time();
		$this->cron->retry_saas_revoke();
		$after = time();

		$this->assertSame( array( 'fails' => 3 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$next = wp_next_scheduled( $this->retry_hook_name );
		$this->assertGreaterThanOrEqual( $before + 15 * MINUTE_IN_SECONDS, $next );
		$this->assertLessThanOrEqual( $after + 15 * MINUTE_IN_SECONDS, $next );
	}

	public function test_an_admin_page_that_sends_one_new_notice_keeps_the_others_scheduled() {
		$requests = $this->record_admin_recovery_requests();
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		update_option( $key, array( 'first' => 0, 'second' => 0 ), false );

		$this->cron->maybe_reconcile_without_core_event();

		$this->assertSame( array( array( 'first', 3 ) ), $requests->getArrayCopy() );
		$this->assertSame( array( 'second' => 0 ), get_option( $key ) );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ) );
	}

	/**
	 * Client 1.12 saved the queue with its retry event and no marker option.
	 * A queue whose marker could not be saved has only its events too.
	 */
	public function test_admin_recovery_finds_a_queue_that_has_no_marker_through_its_events() {
		$requests = $this->record_admin_recovery_requests();
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$overdue  = time() - 2 * HOUR_IN_SECONDS;
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Cron::RECONCILE_HOOK );

		update_option( $key, array( 'retry' => 1 ), false );
		wp_schedule_single_event( $overdue, $this->retry_hook_name );
		$this->assertFalse( get_option( $key . '_active' ), 'fixture: the queue has no marker' );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'retry', 3 ) ), $requests->getArrayCopy() );

		unset( $GLOBALS['trustedlogin_admin_recovery_attempted'] );
		update_option( $key, array( 'new' => 0 ), false );
		wp_schedule_single_event( $overdue, $this->retry_hook_name, array( 'initial' ) );
		$this->assertFalse( get_option( $key . '_active' ), 'fixture: the queue has no marker' );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name ), 'fixture: only the first-attempt event is scheduled' );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'retry', 3 ), array( 'new', 3 ) ), $requests->getArrayCopy() );
	}

	public function test_cleanup_outside_wp_cron_does_not_send_pending_notices() {
		$requests = $this->record_revoke_requests();
		$this->assertTrue( $this->cron->queue_saas_revoke( 'new', true ) );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'older', 2 ) );
		wp_clear_scheduled_hook( $this->retry_hook_name, array( 'initial' ) );
		wp_clear_scheduled_hook( $this->retry_hook_name );
		$this->assertFalse( wp_doing_cron(), 'fixture: this request is not a WP-Cron run' );

		$this->cron->reconcile();

		$this->assertCount( 0, $requests );
		$this->assertSame( array( 'new' => 0, 'older' => 2 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_hourly_cleanup_sends_a_new_notice_whose_event_was_lost_while_retries_wait() {
		$requests = $this->record_revoke_requests();
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertTrue( $this->cron->queue_saas_revoke( 'new', true ) );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'older', 2 ) );
		$retry_time = wp_next_scheduled( $this->retry_hook_name );
		$this->assertNotFalse( $retry_time );
		wp_clear_scheduled_hook( $this->retry_hook_name, array( 'initial' ) );

		$this->cron->reconcile();

		$this->assertSame( array( array( 'new', 15 ) ), $requests->getArrayCopy() );
		$this->assertSame( array( 'older' => 2 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertSame( $retry_time, wp_next_scheduled( $this->retry_hook_name ) );
	}

	/**
	 * @dataProvider provide_failures
	 *
	 * @param \Throwable $failure Thrown by another plugin's callback.
	 */
	public function test_a_failure_while_recovering_notices_does_not_leave_the_cleanup( $failure ) {
		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'pending' ) );
		wp_clear_scheduled_hook( $this->retry_hook_name );
		$thrown = 0;
		add_filter(
			'trustedlogin/' . $this->ns . '/meets_ssl_requirement',
			function () use ( $failure, &$thrown ) {
				++$thrown;
				throw $failure;
			}
		);

		$this->cron->reconcile();

		$this->assertGreaterThan( 0, $thrown, 'fixture: the callback must have run inside the cleanup' );
		$this->assertSame( array( 'pending' => 1 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function provide_failures() {
		return array(
			'exception' => array( new \RuntimeException( 'a callback failed' ) ),
			'error'     => array( new \TypeError( 'a callback failed' ) ),
		);
	}

	/**
	 * WordPress sends its loopback request with the array this filter returns.
	 */
	public function test_the_cron_request_filter_returns_the_request_unchanged() {
		$this->cron->init();
		$request = array(
			'url'  => site_url( 'wp-cron.php' ),
			'key'  => sprintf( '%.22F', microtime( true ) ),
			'args' => array(
				'timeout'  => 0.01,
				'blocking' => false,
			),
		);

		$this->assertSame( $request, apply_filters( 'cron_request', $request, $request['key'] ) );
	}

	public function test_a_revoke_without_a_usable_grant_id_is_never_queued() {
		$this->cron->init();

		$this->assertFalse( $this->cron->queue_saas_revoke( '', true ) );
		$this->assertFalse( $this->cron->queue_saas_revoke( 12345, true ) );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ) );
	}

	/**
	 * A revoke made without HTTPS, or by the admin fallback, is kept even when
	 * nothing in the request listens for the retry event.
	 */
	public function test_a_notice_that_must_be_kept_is_queued_without_a_listener_for_the_retry_event() {
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		$this->assertFalse( has_action( $this->retry_hook_name ), 'fixture: nothing listens for the retry event' );

		$this->assertFalse( $this->cron->queue_saas_revoke( 'optional' ) );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );

		$added = false;
		$this->assertTrue( $this->cron->queue_saas_revoke( 'required', true, $added ) );
		$this->assertTrue( $added );
		$this->assertSame( array( 'required' => 0 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	/**
	 * Another request can remove a notice after this one has read the queue.
	 */
	public function test_a_batch_leaves_out_a_notice_removed_since_the_queue_was_read_and_sends_the_rest() {
		global $wpdb;

		$requests = $this->record_revoke_requests();
		$key      = 'tl_' . $this->ns . '_pending_saas_revoke';
		$queue    = new RevokeQueue( $this->ns );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'extended' ) );
		$this->assertTrue( $this->cron->queue_saas_revoke_retry( 'other' ) );
		$cached = array( 'extended' => 1, 'other' => 1 );
		$this->assertSame( $cached, $queue->read() );

		$row     = array( 'option_value' => maybe_serialize( array( 'other' => 1 ) ) );
		$updated = $wpdb->update( $wpdb->options, $row, array( 'option_name' => $key ) );
		$this->assertSame( 1, $updated, 'fixture: the removal must be written behind the object cache. ' . $wpdb->last_error );
		$this->assertSame( $cached, $queue->read(), 'fixture: this request must still have the old queue cached' );

		$this->cron->retry_saas_revoke();

		$this->assertSame( array( array( 'other', 15 ) ), $requests->getArrayCopy() );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_reschedule_reports_failure_and_keeps_the_timer_when_an_old_one_cannot_be_cleared() {
		$identifier = str_repeat( 'y', 32 );
		$hash       = Encryption::hash( $identifier );
		$first      = time() + HOUR_IN_SECONDS;
		$this->assertTrue( $this->cron->schedule( $first, $identifier ) );
		add_filter(
			'pre_clear_scheduled_hook',
			function ( $pre, $hook, $args ) {
				return 2 === count( $args ) ? false : $pre;
			},
			10,
			3
		);

		$this->assertFalse( $this->cron->reschedule( time() + DAY_IN_SECONDS, $identifier ) );
		$this->assertSame( $first, wp_next_scheduled( $this->hook_name, array( $hash, 'expiry' ) ) );
	}

	public function test_a_scheduled_cleanup_does_nothing_when_the_grant_is_already_gone() {
		$requests = $this->record_revoke_requests();
		$hook     = 'trustedlogin/' . $this->ns . '/access/revoked';
		$before   = did_action( $hook );

		$this->cron->revoke( md5( 'a grant that was removed' ), 'expiry' );

		$this->assertCount( 0, $requests );
		$this->assertSame( $before, did_action( $hook ) );
	}
}
