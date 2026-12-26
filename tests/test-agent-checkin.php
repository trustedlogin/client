<?php
/**
 * Each agent run counts as one support login at the TrustedLogin service.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Keys;
use TrustedLogin\Agent\Registry;
use TrustedLogin\Agent\Route;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The service holds a login when the vendor reads the site's envelope, and counts it when the site checks the run in.
 *
 * @group agent
 */
class TrustedLoginAgentCheckInTest extends AgentTestCase {

	/**
	 * The agent grant made with support access.
	 *
	 * @var array
	 */
	private $grant;

	/**
	 * Secret ID of the support login.
	 *
	 * @var string
	 */
	private $secret_id;

	public function setUp(): void {
		parent::setUp();

		$this->grant     = $this->grant_with_agent();
		$this->secret_id = $this->support()->get_secret_id( $this->support_id() );

		$this->assertNotEmpty( $this->secret_id );
	}

	/**
	 * Starts a run: the vendor reads the envelope, so the service holds one login.
	 *
	 * @return string Run ID.
	 */
	private function start_run() {
		AgentSite::write( AgentSite::HOLDS, array_merge( AgentSite::read_list( AgentSite::HOLDS ), array( $this->secret_id ) ) );

		return Codec::random_id();
	}

	/**
	 * Signs a call of a run.
	 *
	 * @param string $run       Run ID.
	 * @param string $operation Operation.
	 *
	 * @return array
	 */
	private function sign_for_run( $run, $operation = 'tl-environment' ) {
		$actor = array(
			'approved_by'    => 'Vendor Admin',
			'connector_user' => 12,
			'id'             => 'bot-1',
			'run'            => $run,
			'type'           => 'bot',
		);

		return $this->sign( $this->grant, $operation, array(), array( 'actor' => $actor ) );
	}

	/**
	 * Fails unless the service received this many check-ins and counted this many logins.
	 *
	 * @param int $checkins Check-ins.
	 * @param int $logins   Logins.
	 */
	private function assert_counted( $checkins, $logins ) {
		$this->assertCount( $checkins, AgentSite::read_list( AgentSite::CHECKINS ), 'Check-ins received.' );
		$this->assertCount( $logins, AgentSite::read_list( AgentSite::LOGINS ), 'Logins counted.' );
	}

	public function test_a_run_checks_in_once() {
		$run = $this->start_run();

		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		}

		$this->assert_counted( 1, 1 );
		$this->assertSame( array(), AgentSite::read_list( AgentSite::HOLDS ), 'The held login is used.' );

		$checkin = AgentSite::read_list( AgentSite::CHECKINS )[0];
		$body    = $checkin['body'];

		$this->assertSame( $this->secret_id, $checkin['secret_id'] );
		$this->assertSame( array(), $checkin['errors'], 'The service takes the body.' );
		$this->assertSame( 204, $checkin['status'] );
		$this->assertEqualsWithDelta( time(), $body['timestamp'], 120 );
		$this->assertNotSame( '', $body['user_agent'] );
		$this->assertArrayHasKey( 'user_ip', $body );
		$this->assertSame( get_site_url(), $body['site_url'] );
		$this->assertSame( 'agent_run', $body['kind'] );
		$this->assertSame( hash( 'sha256', $run ), $body['run'] );

		$events = $this->events( $this->grant['id'], 'checkin' );

		$this->assertCount( 1, $events );
		$this->assertSame( $run, $events[0]['run_id'] );
		$this->assertSame( 'Vendor Admin', $events[0]['actor_approved_by'] );
	}

	/**
	 * Calls of an earlier run can still have both places when the next run starts.
	 */
	public function test_a_run_that_finds_no_place_does_not_check_in() {
		global $wpdb;

		$slots = $this->agent->storage()->table( 'slots' );
		$run   = $this->start_run();

		foreach ( Route::SLOTS as $slot ) {
			$id = Codec::random_id();
			$wpdb->insert(
				$this->agent->storage()->table( 'admissions' ),
				array(
					'id'          => $id,
					'grant_id'    => $this->grant['id'],
					'nonce_key'   => 'test:' . $id,
					'epoch'       => 1,
					'admitted_at' => time(),
					'deadline_at' => time() + 60,
					'charged'     => 1,
				)
			);
			$wpdb->update( $slots, array( 'holder' => $id ), array( 'grant_id' => $this->grant['id'], 'slot' => $slot ) );
		}

		$this->assert_refused( 429, 'busy', AgentSite::call( $this->sign_for_run( $run ) ) );
		$this->assert_counted( 0, 0 );

		$wpdb->update( $slots, array( 'holder' => '' ), array( 'grant_id' => $this->grant['id'] ) );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		$this->assert_counted( 1, 1 );
	}

	/**
	 * The last call of a grant can still run when the next run starts. That run can do nothing on this grant.
	 */
	public function test_a_run_on_a_used_up_grant_does_not_check_in() {
		global $wpdb;

		$run = $this->start_run();
		$id  = Codec::random_id();
		$wpdb->insert(
			$this->agent->storage()->table( 'admissions' ),
			array(
				'id'          => $id,
				'grant_id'    => $this->grant['id'],
				'nonce_key'   => 'test:' . $id,
				'epoch'       => 1,
				'admitted_at' => time(),
				'deadline_at' => time() + 60,
				'charged'     => 1,
			)
		);
		$wpdb->query( $wpdb->prepare( "UPDATE {$this->agent->storage()->table( 'grants' )} SET call_count = call_cap WHERE id = %s", $this->grant['id'] ) );

		$this->assert_refused( 429, 'cap_reached', AgentSite::call( $this->sign_for_run( $run ) ) );
		$this->assert_counted( 0, 0 );
	}

	public function test_a_failed_check_in_gives_its_place_back() {
		global $wpdb;

		AgentSite::write( AgentSite::CHECKIN_REFUSED, 'run_not_held' );
		$this->assert_refused( 409, 'run_not_held', AgentSite::call( $this->sign_for_run( $this->start_run() ) ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->agent->storage()->table( 'slots' )} WHERE grant_id = %s AND holder <> ''", $this->grant['id'] ) ) );
	}

	/**
	 * A run that only asks for what the customer did not allow did nothing on the site, so it is not a login.
	 */
	public function test_a_run_checks_in_at_its_first_call_that_can_go_ahead() {
		$run = $this->start_run();

		$this->assert_refused( 403, 'not_granted', AgentSite::call( $this->sign_for_run( $run, 'get-settings' ) ) );
		$this->assert_refused( 400, 'unknown_operation', AgentSite::call( $this->sign_for_run( $run, 'no-such-op' ) ) );
		$this->assert_counted( 0, 0 );

		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		$this->assert_counted( 1, 1 );
	}

	public function test_a_later_run_checks_in_again() {
		foreach ( array( $this->start_run(), $this->start_run() ) as $run ) {
			$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
			$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		}

		$this->assert_counted( 2, 2 );
	}

	public function test_a_run_that_goes_on_after_another_run_does_not_check_in_again() {
		$first  = $this->start_run();
		$second = $this->start_run();

		foreach ( array( $first, $second, $first, $second ) as $run ) {
			$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		}

		$this->assert_counted( 2, 2 );
		$this->assertCount( 2, $this->events( $this->grant['id'], 'checkin' ) );
	}

	/**
	 * @dataProvider refusals
	 */
	public function test_the_vendor_learns_why_the_service_does_not_count_the_run( $code ) {
		$run = $this->start_run();

		AgentSite::write( AgentSite::CHECKIN_REFUSED, $code );

		$this->assert_refused( 409, $code, AgentSite::call( $this->sign_for_run( $run ) ) );
		$this->assertContains( "denied({$code})", $this->event_names( $this->grant['id'] ) );
		$this->assertCount( 0, $this->events( $this->grant['id'], 'intent' ), 'Nothing ran.' );
		$this->assertCount( 0, $this->events( $this->grant['id'], 'checkin' ) );
		$this->assertSame( 0, (int) $this->grant_row( $this->grant['id'] )['call_count'] );

		// The Connector confirms the login, or reads the envelope again, and goes on with the same run.
		AgentSite::write( AgentSite::CHECKIN_REFUSED, null );

		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		$this->assert_counted( 2, 1 );
	}

	public function refusals() {
		return array(
			'the vendor has not confirmed the login' => array( 'login_not_confirmed' ),
			'no login is held for the run'           => array( 'run_not_held' ),
		);
	}

	public function test_a_refusal_the_site_does_not_know_is_a_failed_check_in() {
		AgentSite::write( AgentSite::CHECKIN_REFUSED, 'something_new' );

		$this->assert_refused( 503, 'checkin_failed', AgentSite::call( $this->sign_for_run( $this->start_run() ) ) );
	}

	public function test_first_calls_at_the_same_time_check_in_once() {
		$run     = $this->start_run();
		$answers = $this->call_at_once( array( $this->sign_for_run( $run ), $this->sign_for_run( $run ), $this->sign_for_run( $run ) ) );
		$worked  = 0;

		foreach ( $answers as $answer ) {
			if ( 200 === $answer[0] ) {
				++$worked;
			} else {
				$this->assertSame( array( 429, 'busy' ), array( $answer[0], $answer[1]['code'] ) );
			}
		}

		$this->assertGreaterThanOrEqual( 1, $worked );
		$this->assert_counted( 1, 1 );
	}

	public function test_nothing_runs_until_the_service_answers() {
		$run = $this->start_run();

		AgentSite::write( AgentSite::CHECKIN_FAILS, 503 );
		$refused = AgentSite::call( $this->sign_for_run( $run ) );

		$this->assertSame( array( 503, 'checkin_failed' ), array( $refused[0], $refused[1]['code'] ) );
		$this->assertCount( 0, $this->events( $this->grant['id'], 'intent' ) );
		$this->assertCount( 0, $this->events( $this->grant['id'], 'outcome' ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $this->grant['id'], "state = 'running'" ) );
		$this->assert_counted( 1, 0 );
		$this->assertCount( 1, AgentSite::read_list( AgentSite::HOLDS ), 'The held login waits.' );

		AgentSite::write( AgentSite::CHECKIN_FAILS, null );

		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		$this->assert_counted( 2, 1 );
	}

	/**
	 * Makes it look as if another call of a run started its check-in.
	 *
	 * @param string $run     Run ID.
	 * @param string $state   State of that check-in.
	 * @param int    $seconds How long ago it started.
	 */
	private function another_call_checks_in( $run, $state, $seconds ) {
		$this->change_grant(
			$this->grant['id'],
			array(
				'checkin_run'   => hash( 'sha256', $run ),
				'checkin_state' => $state,
				'checkin_at'    => time() - $seconds,
			)
		);
	}

	public function test_a_call_is_told_to_wait_while_another_checks_the_run_in() {
		$run = $this->start_run();

		$this->another_call_checks_in( $run, 'pending', 5 );
		$this->assert_refused( 429, 'busy', AgentSite::call( $this->sign_for_run( $run ) ) );
		$this->assert_counted( 0, 0 );

		$this->another_call_checks_in( $run, 'pending', 31 );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0], 'That call stopped before it was done.' );
		$this->assert_counted( 1, 1 );
	}

	public function test_a_call_goes_on_when_another_has_just_checked_the_run_in() {
		$run = $this->start_run();

		$this->before_statement(
			"/SET checkin_run = /",
			function () use ( $run ) {
				$this->another_call_checks_in( $run, 'done', 0 );
			}
		);

		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );
		$this->assert_counted( 0, 0 );
	}

	public function test_a_failed_check_in_of_one_run_leaves_the_other_checked_in() {
		$first  = $this->start_run();
		$second = $this->start_run();

		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $first ) )[0] );

		AgentSite::write( AgentSite::CHECKIN_FAILS, 503 );
		$this->assertSame( 503, AgentSite::call( $this->sign_for_run( $second ) )[0] );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $first ) )[0] );

		AgentSite::write( AgentSite::CHECKIN_FAILS, null );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $second ) )[0] );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $first ) )[0] );
		$this->assert_counted( 3, 2 );
	}

	public function test_a_check_in_waits_until_the_service_has_tried_everything() {
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $this->start_run() ) )[0] );

		$waits = 0;
		foreach ( AgentSite::$requests as $request ) {
			if ( false !== strpos( $request['url'], '/verify-identifier' ) ) {
				$waits = $request['args']['timeout'];
			}
		}

		$this->assertGreaterThan( 6, $waits, 'The service tries for up to 6 seconds.' );
		$this->assertLessThan( 27, Keys::FETCH_BUDGET + $waits + Registry::MAX_DEADLINE, 'The vendor waits 30 seconds for the answer to a call.' );
	}

	public function test_the_time_of_an_action_starts_after_the_check_in() {
		global $wpdb;

		$run  = $this->start_run();
		$slow = static function ( $answer, $args, $url ) {
			if ( false !== strpos( $url, '/verify-identifier' ) ) {
				sleep( 2 );
			}

			return $answer;
		};

		add_filter( 'pre_http_request', $slow, 1, 3 );
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( $run ) )[0] );

		$admissions = $this->agent->storage()->table( 'admissions' );
		$has        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT deadline_at - admitted_at FROM {$admissions} WHERE grant_id = %s", $this->grant['id'] ) );

		$this->assertGreaterThanOrEqual( $this->agent->registry()->get( 'tl-environment' )['deadline_seconds'] + 2, $has );
	}

	public function test_a_request_link_grant_does_not_check_in() {
		$this->collect_deliveries();
		$grant = $this->grant_from_link();

		$this->assertIsArray( $grant );
		$this->assertNotSame( '', (string) $grant['support_id'], 'It lives with support access.' );
		$this->assertSame( 200, $this->call( $grant )[0] );
		$this->assert_counted( 0, 0 );
	}

	public function test_ending_the_grant_does_not_check_in() {
		$this->assertSame( 200, AgentSite::call( $this->sign_for_run( Codec::random_id(), 'end' ) )[0] );
		$this->assert_counted( 0, 0 );
	}
}
