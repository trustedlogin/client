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

		unset( $GLOBALS['trustedlogin_admin_recovery_attempted'] );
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
			wp_next_scheduled( $this->hook_name, array( $hashed ) ),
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
			wp_next_scheduled( $this->hook_name, array( $hashed ) ),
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

	public function test_admin_fallback_delivers_a_notification_when_cron_is_overdue() {
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->cron->init();
		$this->assertTrue( $this->cron->queue_saas_revoke( 'pending' ) );
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		$sent = 0;
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args ) use ( &$sent ) {
				if ( 'DELETE' === $args['method'] ) {
					++$sent;
				}
				return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
			},
			9,
			2
		);
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( 1, $sent );
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
		$this->assertFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ) );
	}

	public function test_admin_recovers_a_consumed_event_while_core_cron_is_running() {
		add_filter( 'trustedlogin/' . $this->ns . '/defer_revoke', '__return_true' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->cron->init();
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', Cron::RECONCILE_HOOK );
		$this->assertTrue( $this->cron->queue_saas_revoke( 'pending' ) );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( 'pending' => 0 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );

		wp_clear_scheduled_hook( $this->retry_hook_name, array( 'initial' ) );
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function () {
				return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
			}
		);
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_admin_recovery_makes_one_short_request_and_preserves_the_backlog() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		$this->cron->init();
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		update_option( $key, array( 'retry' => 2, 'first' => 0, 'second' => 0 ) );
		$requests = array();
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$requests ) {
				$requests[] = array( basename( $url ), $args['timeout'] );
				return new \WP_Error( 'offline', 'offline' );
			},
			9,
			3
		);

		$this->cron->maybe_reconcile_without_core_event();
		$another = new Cron( $this->config, $this->logging );
		$another->maybe_reconcile_without_core_event();
		$this->assertSame( array( array( 'first', 3 ) ), $requests );
		$queue = get_option( $key );
		$this->assertSame( 1, $queue['first'] );
		$this->assertSame( 0, $queue['second'] );
		$this->assertSame( 2, $queue['retry'] );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) ) );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name ) );
	}

	public function test_admin_recovery_keeps_unscheduled_work_and_gives_other_retries_a_turn() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		$this->cron->init();
		add_filter( 'pre_schedule_event', '__return_false' );
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		$sent = array();
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$sent ) {
				$sent[] = basename( $url );
				return new \WP_Error( 'offline', 'offline' );
			},
			9,
			3
		);
		$this->assertTrue( $this->cron->queue_saas_revoke( 'new', true ) );
		$this->cron->queue_saas_revoke_retry( 'older', 2 );
		$this->cron->queue_saas_revoke_retry( 'waiting', 1 );
		for ( $page = 0; $page < 3; ++$page ) {
			unset( $GLOBALS['trustedlogin_admin_recovery_attempted'] );
			$this->cron->maybe_reconcile_without_core_event();
			$this->assertCount( $page + 1, $sent );
		}
		$this->assertSame( array( 'new', 'older', 'waiting' ), $sent );
		$this->assertSame( array( 'new' => 1, 'older' => 3, 'waiting' => 2 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
	}

	public function test_admin_retry_leaves_unattempted_counts_alone_and_cron_can_finish() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		$this->cron->init();
		$key = 'tl_' . $this->ns . '_pending_saas_revoke';
		update_option( $key, array( 'one' => 2, 'two' => 3, 'three' => 4 ) );
		$requests = array();
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$requests ) {
				$requests[ basename( $url ) ] = $args['timeout'];
				return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
			},
			9,
			3
		);

		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( 'one' => 3 ), $requests );
		$this->assertSame( array( 'two' => 3, 'three' => 4 ), get_option( $key ) );
		$this->assertNotFalse( wp_next_scheduled( $this->retry_hook_name ) );

		wp_clear_scheduled_hook( $this->retry_hook_name );
		do_action( $this->retry_hook_name );
		$this->assertSame( array( 'one' => 3, 'two' => 15, 'three' => 15 ), $requests );
		$this->assertFalse( get_option( $key ) );
	}

	public function test_admin_fallback_retries_overdue_notifications_only() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->cron->init();
		wp_unschedule_hook( Cron::RECONCILE_HOOK );
		add_filter( 'trustedlogin/' . $this->ns . '/meets_ssl_requirement', '__return_true' );
		add_filter(
			'pre_http_request',
			function () {
				return array( 'response' => array( 'code' => 204 ), 'headers' => array(), 'body' => '' );
			}
		);
		$this->cron->queue_saas_revoke_retry( 'failed' );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertSame( array( 'failed' => 1 ), get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );

		Utils::delete_transient( sprintf( Cron::RECONCILE_FALLBACK_TRANSIENT, $this->ns ) );
		wp_clear_scheduled_hook( $this->retry_hook_name );
		wp_schedule_single_event( time() - 30, $this->retry_hook_name );
		$this->cron->maybe_reconcile_without_core_event();
		$this->assertFalse( get_option( 'tl_' . $this->ns . '_pending_saas_revoke' ) );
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
		$secret_id = 'successcase-deadbeefdeadbeefdead';
		$this->cron->queue_saas_revoke_retry( $secret_id );

		// Stub the SaaS DELETE to succeed.
		$filter = static function ( $preempt, $args, $url ) {
			if ( false !== strpos( (string) $url, '/api/v1/sites/' )
				&& isset( $args['method'] ) && 'DELETE' === $args['method'] ) {
				return array(
					'response' => array( 'code' => 204, 'message' => '' ),
					'body'     => '',
					'headers'  => array(),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter, 9, 3 );

		try {
			$this->cron->retry_saas_revoke();

			$queue = get_option( 'tl_' . $this->ns . '_pending_saas_revoke', 'deleted' );
			$this->assertTrue(
				'deleted' === $queue || ( is_array( $queue ) && empty( $queue ) ),
				'queue must be cleared after successful retry'
			);
		} finally {
			remove_filter( 'pre_http_request', $filter, 9 );
		}
	}

	/**
	 * @covers \TrustedLogin\Cron::retry_saas_revoke()
	 *
	 * On failure, the attempt counter advances and a new retry event is
	 * scheduled with backoff. After MAX_SAAS_REVOKE_RETRIES failed
	 * attempts the secret_id is dropped from the queue (gives up cleanly).
	 */
	public function test_retry_saas_revoke_drops_after_max_retries() {
		$secret_id = 'givesupcase-deadbeefdeadbeefdead';

		// Pre-seed the queue at the LAST allowable attempt so the next
		// failed handler call exhausts the cap.
		$this->cron->queue_saas_revoke_retry( $secret_id, Cron::MAX_SAAS_REVOKE_RETRIES );

		// Force every SaaS DELETE to fail.
		$filter = static function ( $preempt, $args, $url ) {
			if ( false !== strpos( (string) $url, '/api/v1/sites/' )
				&& isset( $args['method'] ) && 'DELETE' === $args['method'] ) {
				return array(
					'response' => array( 'code' => 500, 'message' => 'Internal' ),
					'body'     => '',
					'headers'  => array(),
					'cookies'  => array(),
					'filename' => null,
				);
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter, 9, 3 );

		try {
			$this->cron->retry_saas_revoke();

			$queue = get_option( 'tl_' . $this->ns . '_pending_saas_revoke', 'deleted' );
			$this->assertTrue(
				'deleted' === $queue || ( is_array( $queue ) && empty( $queue ) ),
				'after MAX retries the secret_id must be dropped from the queue'
			);
		} finally {
			remove_filter( 'pre_http_request', $filter, 9 );
		}
	}
}
