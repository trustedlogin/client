<?php
/**
 * Signed calls to the agent address of a site.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Keys;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Calls go through the site's REST server with their headers, body and signature.
 * Calls that must overlap come from PHP processes of their own.
 *
 * @group agent
 */
class TrustedLoginAgentRouteTest extends AgentTestCase {

	public function test_an_unsigned_request_is_refused_and_leaves_no_trace() {
		$grant  = $this->mint();
		$events = $this->events( $grant['id'] );

		$unsigned = array(
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => '{}',
		);

		$this->assert_refused( 400, 'bad_request', AgentSite::call( $unsigned ) );
		$this->assertSame( $events, $this->events( $grant['id'] ) );
	}

	/**
	 * The vendor signed each of these, so only the check of the request itself refuses them.
	 *
	 * @dataProvider malformed_requests
	 */
	public function test_a_malformed_request_is_refused_and_leaves_no_trace( array $changes, array $headers = array() ) {
		$grant  = $this->mint();
		$events = $this->events( $grant['id'] );
		$signed = $this->sign( $grant, 'tl-environment', array(), $changes );

		$signed['headers'] = array_filter( array_merge( $signed['headers'], $headers ) );

		$this->assert_refused( 400, 'bad_request', AgentSite::call( $signed ) );
		$this->assertSame( $events, $this->events( $grant['id'] ) );
		$this->assertSame( 0, (int) $this->grant_row( $grant['id'] )['adm_count'] );
	}

	public function malformed_requests() {
		$actor = array(
			'id'   => 'bot-1',
			'run'  => 'run-1',
			'type' => 'bot',
		);

		return array(
			'more than 64 KB'              => array( array( 'body' => '{"operation":"tl-environment","input":{}}' . str_repeat( ' ', 65536 ) ) ),
			'a list'                       => array( array( 'body' => '[]' ) ),
			'no input'                     => array( array( 'body' => '{"operation":"tl-environment"}' ) ),
			'input that is a list'         => array( array( 'body' => '{"operation":"tl-environment","input":[]}' ) ),
			'a field nobody knows'         => array( array( 'body' => '{"operation":"tl-environment","input":{},"extra":1}' ) ),
			'another action in the body'   => array( array( 'body' => '{"operation":"tl-plugins","input":{}}' ) ),
			'no run'                       => array( array( 'actor' => array_diff_key( $actor, array( 'run' => 1 ) ) ) ),
			'neither a person nor a bot'   => array( array( 'actor' => array_merge( $actor, array( 'type' => 'admin' ) ) ) ),
			'no nonce'                     => array( array(), array( 'X-TL-Nonce' => '' ) ),
			'a grant ID of the wrong form' => array( array(), array( 'X-TL-Grant' => "' OR 1=1" ) ),
			'a short signature'            => array( array(), array( 'X-TL-Signature' => 'c2hvcnQ' ) ),
		);
	}

	/**
	 * A copy of a site has its grants too.
	 *
	 * @dataProvider sites_of_a_copied_grant
	 */
	public function test_a_grant_that_was_made_on_another_site_is_refused( array $made_on ) {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], $made_on );

		$this->assert_refused( 401, 'unauthorized', $this->call( $grant ) );
		$this->assertSame( 0, (int) $this->grant_row( $grant['id'] )['adm_count'] );
	}

	public function sites_of_a_copied_grant() {
		return array(
			'another address'             => array( array( 'audience' => 'https://live.test' ) ),
			'another site of the network' => array( array( 'blog_id' => 987 ) ),
		);
	}

	public function test_a_call_with_a_wrong_signature_does_not_make_the_site_fetch_keys() {
		$grant = $this->mint();
		$gate  = $this->agent->storage()->option( 'keyfetch' );
		$this->cache_keys( $this->key, 'active', time() - 700 );

		$this->assert_refused( 401, 'unauthorized', $this->call( $grant, 'tl-environment', array(), array( 'sign_with' => self::new_key()['secret'] ) ) );

		$this->assertSame( array( 0, '0' ), array( (int) AgentSite::read( AgentSite::KEY_LIST_SERVED ), AgentSite::read( $gate ) ) );
		$this->assertCount( 0, $this->events( $grant['id'], 'denied' ) );
	}

	public function test_a_call_with_the_login_of_a_user_is_refused() {
		$grant = $this->mint();

		add_filter(
			'rest_pre_dispatch',
			static function ( $answer ) {
				wp_set_current_user( 1 );

				return $answer;
			}
		);

		$this->assert_refused( 400, 'bad_request', $this->call( $grant ) );
	}

	public function test_a_signed_call_is_answered_counted_and_recorded() {
		global $wpdb;

		$grant  = $this->mint();
		$answer = $this->call( $grant );

		$this->assert_answered( $answer );
		$this->assertSame( $GLOBALS['wp_version'], $answer[1]['result']['wordpress_version'] );

		$row = $this->grant_row( $grant['id'] );

		$this->assertSame( 1, (int) $row['call_count'] );
		$this->assertSame( 1, (int) $row['adm_count'] );
		$this->assertContains( 'intent', $this->event_names( $grant['id'] ) );
		$this->assertContains( 'outcome(released)', $this->event_names( $grant['id'] ) );

		$outcome = $this->events( $grant['id'], 'outcome' )[0];

		$this->assertSame( 64, strlen( $outcome['output_hash'] ) );
		$this->assertGreaterThan( 0, (int) $outcome['output_bytes'] );

		$intent = $this->events( $grant['id'], 'intent' )[0];

		$this->assertStringStartsWith( "TL-AGENT-1\nPOST\nhttps://tl-customer.test\n", $intent['canonical'] );
		$this->assertNotSame( '', $intent['signature'] );
		$this->assertStringContainsString( 'tl-environment', $intent['body'] );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ), 'The slot is free again.' );
	}

	public function test_both_forms_of_the_address_sign_the_same_route() {
		$this->set_permalink_structure( '/%postname%/' );

		$grant  = $this->mint();
		$pretty = rest_url( ltrim( AgentSite::ROUTE, '/' ) );

		$this->assertSame( 'https://tl-customer.test/wp-json' . AgentSite::ROUTE, $pretty );
		$this->assert_answered( $this->call( $grant ) );
		$this->assert_answered( AgentSite::call( $this->sign( $grant, 'tl-environment' ), $pretty ) );

		$routes = array();
		foreach ( $this->events( $grant['id'], 'intent' ) as $event ) {
			$routes[] = explode( "\n", $event['canonical'] )[3];
		}

		$this->assertSame( array( AgentSite::ROUTE, AgentSite::ROUTE ), $routes );
	}

	public function test_an_old_key_list_is_fetched_again() {
		$grant = $this->mint();

		$this->cache_keys( $this->key, 'active', time() - 600 );
		$this->assertSame( 0, (int) AgentSite::read( AgentSite::KEY_LIST_SERVED ) );
		$this->assert_answered( $this->call( $grant ) );

		$cached = $this->agent->keys()->cached();

		$this->assertSame( 1, (int) AgentSite::read( AgentSite::KEY_LIST_SERVED ) );
		$this->assertLessThan( 30, time() - (int) $cached['generated_at'] );
		$this->assertSame( array( $this->key['id'] ), array_keys( $cached['keys'] ) );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_the_call_log_names_who_approved_the_bot() {
		$grant    = $this->mint();
		$approver = 'Dana <script>alert(1)</script> ' . str_repeat( 'é', 120 );
		$actor    = array(
			'approved_by'    => $approver,
			'approved_until' => time() + HOUR_IN_SECONDS,
			'connector_user' => 12,
			'id'             => 'bot-1',
			'run'            => $grant['run_ref'],
			'type'           => 'bot',
		);

		$this->assert_answered( $this->call( $grant ) );
		$this->assert_answered( $this->call( $grant, 'tl-environment', array(), array( 'actor' => $actor ) ) );

		$approved = array_values( array_filter( wp_list_pluck( $this->events( $grant['id'], 'intent' ), 'actor_approved_by' ) ) );

		$this->assertSame( array( mb_substr( $approver, 0, 100 ) ), $approved, 'The name is cut to 100 characters.' );

		$claims = implode( '', wp_list_pluck( $this->events( $grant['id'], 'intent' ), 'canonical' ) );

		$this->assertStringContainsString( Codec::b64url_encode( Codec::canonical_json( $actor ) ), $claims, 'The signed text keeps the whole claim.' );

		$html = $this->agent->screen()->access_list_html( array(), '' );

		$this->assertStringContainsString( 'approved by Dana &lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( '>Support bot bot-1</td>', $html, 'A call without an approver shows the bot.' );
	}

	public function test_a_vendor_operation_returns_its_fields() {
		$answer = $this->call( $this->mint( array( 'get-settings' ) ), 'get-settings' );

		$this->assert_answered( $answer );
		$this->assertSame( array( 'blogname', 'timezone_string' ), array_keys( $answer[1]['result'] ) );
	}

	public function test_php_errors_answers() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'tl-php-errors is offered only on a single site.' );
		}

		$answer = $this->call( $this->mint( array( 'tl-php-errors' ) ), 'tl-php-errors', array( 'since_minutes' => 1440 ) );

		$this->assert_answered( $answer );
		$this->assertArrayHasKey( 'available', $answer[1]['result'] );
	}

	public function test_site_health_answers() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'tl-site-health is offered only on a single site.' );
		}

		$answer = $this->call( $this->mint( array( 'tl-site-health' ) ), 'tl-site-health' );

		$this->assert_answered( $answer );
		$this->assertSame( 'wp-core', $answer[1]['result']['sections'][0]['id'] );
	}

	public function test_a_call_that_is_not_signed_for_this_grant_and_site_is_refused_and_leaves_no_trace() {
		$grant  = $this->mint();
		$before = array( $this->grant_row( $grant['id'] ), $this->events( $grant['id'] ) );

		$other_body         = $this->sign( $grant, 'tl-environment' );
		$other_body['body'] = '{"operation":"tl-environment","input":{"x":1}}';

		$unknown = array(
			'id'      => Codec::random_id(),
			'run_ref' => Codec::random_id(),
		);

		$this->assert_refused( 401, 'unauthorized', $this->call( $grant, 'tl-environment', array(), array( 'sign_with' => self::new_key()['secret'] ) ) );
		$this->assert_refused( 401, 'unauthorized', AgentSite::call( $other_body ) );
		$this->assert_refused( 401, 'unauthorized', $this->call( $grant, 'tl-environment', array(), array( 'ts' => time() - 120 ) ) );
		$this->assert_refused( 401, 'unauthorized', $this->call( $grant, 'tl-environment', array(), array( 'audience' => 'https://staging.example.com' ) ) );
		$this->assert_refused( 401, 'unauthorized', $this->call( $unknown ) );

		$this->assertSame( $before, array( $this->grant_row( $grant['id'] ), $this->events( $grant['id'] ) ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'] ) );
	}

	public function test_a_grant_made_for_another_address_is_refused() {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], array( 'audience' => 'https://staging.example.com' ) );
		$before = $this->grant_row( $grant['id'] );

		$this->assert_refused( 401, 'unauthorized', $this->call( $grant, 'tl-environment', array(), array( 'audience' => 'https://staging.example.com' ) ) );
		$this->assertSame( $before, $this->grant_row( $grant['id'] ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'] ) );
	}

	public function test_a_request_works_once() {
		$grant  = $this->mint();
		$signed = $this->sign( $grant, 'tl-environment' );

		$this->assert_answered( AgentSite::call( $signed ) );
		$this->assert_refused( 409, 'replay', AgentSite::call( $signed ) );
		$this->assertSame( 1, (int) $this->grant_row( $grant['id'] )['call_count'], 'The second one is not counted.' );
		$this->assertContains( 'denied(replay)', $this->event_names( $grant['id'] ) );
	}

	public function test_a_request_does_not_work_again_after_the_grant_ended() {
		$grant  = $this->mint();
		$signed = $this->sign( $grant, 'tl-environment' );

		$this->assert_answered( AgentSite::call( $signed ) );
		$this->agent->grants()->end( $grant['id'], 'customer' );
		$this->assert_refused( 409, 'ended', AgentSite::call( $signed ) );
	}

	public function test_only_granted_operations_run_with_valid_input() {
		$grant = $this->mint( array( 'tl-environment', 'sdk-test-slow' ) );
		$staff = array(
			'connector_user' => 3,
			'id'             => '3',
			'run'            => $grant['run_ref'],
			'type'           => 'staff',
		);

		$this->assert_refused( 403, 'not_granted', $this->call( $grant, 'get-settings' ) );
		$this->assert_refused( 400, 'unknown_operation', $this->call( $grant, 'no-such-op' ) );
		$this->assert_refused( 400, 'invalid_input', $this->call( $grant, 'sdk-test-slow', array( 'seconds' => 5000 ) ) );
		$this->assert_refused( 403, 'actor_not_allowed', $this->call( $grant, 'tl-environment', array(), array( 'actor' => $staff ) ) );

		$this->change_grant( $grant['id'], array( 'operations' => wp_json_encode( array( 'tl-environment' => str_repeat( 'a', 64 ) ) ) ) );
		$this->assert_refused( 400, 'operation_changed', $this->call( $grant ) );

		$this->assertSame( 5, $this->count_rows( 'admissions', $grant['id'], "state = 'aborted' AND charged = 0" ) );
		$this->assertSame( 0, (int) $this->grant_row( $grant['id'] )['call_count'] );
		$this->assertCount( 5, $this->events( $grant['id'], 'denied' ), 'Each refusal is recorded.' );
	}

	public function test_an_operation_that_writes_changes_nothing_and_returns_nothing() {
		$grant = $this->mint( array( 'sdk-test-write' ) );
		AgentSite::write( AgentSite::CANARY, 'untouched' );

		$this->assert_refused( 503, 'withheld', $this->call( $grant, 'sdk-test-write' ) );
		$this->assertSame( 'untouched', AgentSite::read( AgentSite::CANARY ) );
		$this->assertContains( 'outcome(withheld:guard:sql)', $this->event_names( $grant['id'] ) );
	}

	public function test_an_operation_sends_no_mail_and_no_requests() {
		$answer = $this->call( $this->mint( array( 'sdk-test-mail' ) ), 'sdk-test-mail' );

		$this->assert_answered( $answer );
		$this->assertFalse( $answer[1]['result']['mail'] );
		$this->assertTrue( $answer[1]['result']['http_blocked'] );
	}

	public function test_ending_the_grant_while_an_operation_runs_withholds_its_result() {
		$grant = $this->mint( array( 'sdk-test-slow' ) );

		$answers = $this->call_at_once(
			array( $this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 4 ) ) ),
			function () use ( $grant ) {
				$this->agent->grants()->end( $grant['id'], 'customer' );
			}
		);

		$this->assert_refused( 409, 'ended', $answers[0] );
		$this->assertContains( 'outcome(withheld:ended)', $this->event_names( $grant['id'] ) );
		$this->assertContains( 'end(customer)', $this->event_names( $grant['id'] ) );
		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'withheld'" ) );
	}

	public function test_pausing_while_an_operation_runs_withholds_its_result_also_after_resume() {
		$grant = $this->mint( array( 'sdk-test-slow' ) );

		$answers = $this->call_at_once(
			array( $this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 4 ) ) ),
			function () use ( $grant ) {
				$this->assertTrue( $this->agent->grants()->pause( $grant['id'], 'customer' ) );
				$this->assertTrue( $this->agent->grants()->resume( $grant['id'] ) );
			}
		);

		$this->assert_refused( 503, 'withheld', $answers[0] );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
	}

	/**
	 * @dataProvider changes_during_a_call
	 */
	public function test_a_result_is_withheld_after_a_change_during_the_call( $code, callable $change ) {
		$grant = $this->mint();

		$this->before_statement(
			"/^INSERT INTO \S+_events.*'intent'/s",
			function () use ( $change ) {
				$change->call( $this );
			}
		);

		$this->assert_refused( 503, $code, $this->call( $grant ) );
		$this->assertCount( 1, $this->events( $grant['id'], 'outcome' ) );
		$this->assertNotContains( 'outcome(released)', $this->event_names( $grant['id'] ) );
	}

	public function changes_during_a_call() {
		return array(
			'the vendor revoked its key'       => array(
				'withheld',
				function () {
					$this->cache_keys( $this->key, 'revoked' );
				},
			),
			'the vendor no longer lists it'    => array(
				'withheld',
				function () {
					$this->cache_keys( self::new_key() );
				},
			),
			'the key list became too old'      => array(
				'withheld',
				function () {
					$this->cache_keys( $this->key, 'active', time() - 601 );
				},
			),
			'the time for the action ran out'  => array(
				'deadline',
				function () {
					global $wpdb;

					$wpdb->query( $wpdb->prepare( "UPDATE {$this->agent->storage()->table( 'admissions' )} SET deadline_at = %d", time() ) );
				},
			),
		);
	}

	public function test_an_action_does_not_run_when_the_site_cannot_record_it() {
		$ran = 0;

		$this->agent->registry()->register(
			'counted',
			array(
				'label'         => 'Counts how often it runs',
				'output_schema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
				),
				'permission'    => '__return_true',
				'execute'       => static function () use ( &$ran ) {
					++$ran;

					return array();
				},
			)
		);

		$grant = $this->mint( array( 'counted' ) );
		$this->before_statement( "/^INSERT INTO \S+_events.*'intent'/s" );

		$this->assert_refused( 503, 'not_configured', $this->call( $grant, 'counted' ) );
		$this->assertSame( 0, $ran );
		$this->assertContains( 'denied(not_configured)', $this->event_names( $grant['id'] ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'], "state = 'running'" ) );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );

		$this->assert_answered( $this->call( $grant, 'counted' ) );
		$this->assertSame( 1, $ran );
	}

	public function test_one_call_left_lets_one_of_two_calls_run() {
		$grant = $this->mint( array( 'sdk-test-slow' ), array( 'call_cap' => 3 ) );
		$this->change_grant( $grant['id'], array( 'call_count' => 2 ) );

		$answers = $this->call_at_once(
			array(
				$this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 2 ) ),
				$this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 2 ) ),
			)
		);

		usort(
			$answers,
			static function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);

		$this->assert_answered( $answers[0] );
		$this->assertSame( 2, $answers[0][1]['result']['slept'] );
		$this->assert_refused( 429, 'cap_reached', $answers[1] );

		$row = $this->grant_row( $grant['id'] );

		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], 'charged = 1' ) );
		$this->assertCount( 1, $this->events( $grant['id'], 'intent' ) );
		$this->assertSame( 3, (int) $row['call_count'] );
		$this->assertSame( 'ended', $row['status'] );
		$this->assertSame( 'call cap', $row['end_reason'] );

		foreach ( array( 'outcome(released)', 'end(call cap)', 'denied(cap_reached)' ) as $event ) {
			$this->assertContains( $event, $this->event_names( $grant['id'] ) );
		}
	}

	public function test_a_call_is_refused_when_another_used_the_last_one_just_before() {
		$grant = $this->mint( array( 'tl-environment' ), array( 'call_cap' => 3 ) );

		$this->before_statement(
			'/SET g\.call_count = /',
			function () use ( $grant ) {
				$this->change_grant( $grant['id'], array( 'call_count' => 3 ) );
			}
		);

		$this->assert_refused( 429, 'cap_reached', $this->call( $grant ) );
		$this->assertCount( 0, $this->events( $grant['id'], 'intent' ) );
	}

	/**
	 * @dataProvider ends_of_the_time
	 */
	public function test_a_grant_whose_time_is_up_just_before_the_call_is_counted_takes_no_call( array $changes, $code, $event ) {
		$grant = $this->mint();

		$this->before_statement(
			'/SET adm_count = /',
			function () use ( $grant, $changes ) {
				$this->change_grant( $grant['id'], $changes );
			}
		);

		$this->assert_refused( 409, $code, $this->call( $grant ) );
		$this->assertSame( $code, $this->grant_row( $grant['id'] )['status'] );
		$this->assertContains( $event, $this->event_names( $grant['id'] ) );
		$this->assertCount( 0, $this->events( $grant['id'], 'intent' ) );
	}

	public function ends_of_the_time() {
		return array(
			'it expired'        => array( array( 'expires_at' => time() - 1 ), 'ended', 'end(expired)' ),
			'nobody used it'    => array( array( 'last_activity_at' => time() - 2 * HOUR_IN_SECONDS ), 'paused', 'pause(inactivity)' ),
		);
	}

	public function test_a_process_that_died_during_the_last_call_does_not_keep_the_grant_open() {
		global $wpdb;

		$grant      = $this->mint( array( 'sdk-test-slow' ), array( 'call_cap' => 1 ) );
		$admissions = $this->agent->storage()->table( 'admissions' );
		$dead       = Codec::random_id();

		$this->change_grant( $grant['id'], array( 'call_count' => 1 ) );
		$wpdb->insert(
			$admissions,
			array(
				'id'          => $dead,
				'grant_id'    => $grant['id'],
				'nonce_key'   => 'test:' . $dead,
				'epoch'       => 1,
				'operation'   => 'sdk-test-slow',
				'admitted_at' => time() - 60,
				'deadline_at' => time() - 45,
				'slot'        => 1,
				'charged'     => 1,
				'state'       => 'running',
			)
		);

		$this->agent->grants()->reconcile();
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'], 'The call may still finish.' );

		$long_ago = array(
			'admitted_at' => time() - 720,
			'deadline_at' => time() - 705,
		);
		$wpdb->update( $admissions, $long_ago, array( 'id' => $dead ) );
		$this->agent->cron();

		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
		$this->assertSame( 'call cap', $this->grant_row( $grant['id'] )['end_reason'] );
		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'aborted'" ) );
	}

	public function test_two_calls_run_at_once_and_a_third_is_told_to_wait() {
		$grant   = $this->mint( array( 'sdk-test-slow' ) );
		$answers = $this->call_at_once(
			array(
				$this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 2 ) ),
				$this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 2 ) ),
				$this->sign( $grant, 'sdk-test-slow', array( 'seconds' => 2 ) ),
			)
		);

		usort(
			$answers,
			static function ( $a, $b ) {
				return $a[0] - $b[0];
			}
		);

		$this->assert_answered( $answers[0] );
		$this->assert_answered( $answers[1] );
		$this->assert_refused( 429, 'busy', $answers[2] );
		$this->assertSame( 2, (int) $this->grant_row( $grant['id'] )['call_count'], 'The third is not counted.' );
	}

	public function test_a_call_that_finds_no_free_place_leaves_the_running_ones_alone() {
		global $wpdb;

		$grant = $this->mint();
		$slots = $this->agent->storage()->table( 'slots' );

		foreach ( array( 1, 2 ) as $slot ) {
			$running = Codec::random_id();

			$wpdb->insert(
				$this->agent->storage()->table( 'admissions' ),
				array(
					'id'          => $running,
					'grant_id'    => $grant['id'],
					'nonce_key'   => 'test:' . $running,
					'epoch'       => 1,
					'operation'   => 'tl-environment',
					'admitted_at' => time(),
					'deadline_at' => time() + 10,
					'slot'        => $slot,
					'charged'     => 1,
					'state'       => 'running',
				)
			);
			$wpdb->query( $wpdb->prepare( "UPDATE {$slots} SET holder = %s, claimed_at = %d WHERE grant_id = %s AND slot = %d", $running, time(), $grant['id'], $slot ) );
		}

		$this->assert_refused( 429, 'busy', $this->call( $grant ) );
		$this->assertSame( 2, $this->count_rows( 'admissions', $grant['id'], "state = 'running'" ) );
		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'aborted'" ) );
		$this->assertSame( 2, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
	}

	public function test_the_inactivity_limit_counts_from_the_first_charged_call() {
		$grant = $this->mint( array( 'tl-environment' ), array( 'expires_at' => time() + 3 * DAY_IN_SECONDS ) );
		$early = array( 'created_at' => time() - 2 * DAY_IN_SECONDS );

		$this->change_grant( $grant['id'], $early );
		$this->agent->cron();
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );

		// A refused request is not charged.
		$this->assert_refused( 400, 'unknown_operation', $this->call( $grant, 'no-such-action' ) );
		$this->assertSame( '0', $this->grant_row( $grant['id'] )['last_activity_at'] );

		// Pausing and resuming it by hand starts nothing either.
		$this->assertTrue( $this->agent->grants()->pause( $grant['id'], 'customer' ) );
		$this->assertTrue( $this->agent->grants()->resume( $grant['id'] ) );
		$this->assertSame( '0', $this->grant_row( $grant['id'] )['last_activity_at'] );

		$this->assert_answered( $this->call( $grant ) );
		$this->assertEqualsWithDelta( time(), (int) $this->grant_row( $grant['id'] )['last_activity_at'], 5 );

		$this->change_grant( $grant['id'], array( 'last_activity_at' => time() - HOUR_IN_SECONDS - 1 ) );
		$this->assert_refused( 409, 'paused', $this->call( $grant ) );
		$this->assertContains( 'pause(inactivity)', $this->event_names( $grant['id'] ) );
	}

	public function test_a_grant_pauses_when_it_was_not_used_and_works_again_after_resume() {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], array( 'last_activity_at' => time() - HOUR_IN_SECONDS - 1 ) );

		$this->assert_refused( 409, 'paused', $this->call( $grant ) );

		$row = $this->grant_row( $grant['id'] );

		$this->assertSame( 'paused', $row['status'] );
		$this->assertSame( 2, (int) $row['epoch'] );
		$this->assertContains( 'pause(inactivity)', $this->event_names( $grant['id'] ) );
		$this->assertSame( '', $this->events( $grant['id'], 'pause' )[0]['actor_id'], 'No person paused it.' );
		$this->assertContains( 'denied(paused)', $this->event_names( $grant['id'] ) );

		$this->assertTrue( $this->agent->grants()->resume( $grant['id'] ) );
		$this->assert_answered( $this->call( $grant ) );
	}

	public function test_an_expired_grant_ends() {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], array( 'expires_at' => time() - 1 ) );

		$this->assert_refused( 409, 'ended', $this->call( $grant ) );
		$this->assertSame( 'expired', $this->grant_row( $grant['id'] )['end_reason'] );
	}

	public function test_too_many_requests_in_a_minute_are_refused() {
		$grant = $this->mint();

		// The limit is per clock minute, so the call must be in the same one.
		if ( 59 === time() % 60 ) {
			sleep( 1 );
		}

		$full = array(
			'adm_slot'         => (int) floor( time() / 60 ) * 1000 + 60,
			'last_activity_at' => time(),
		);

		$this->change_grant( $grant['id'], $full );
		$this->assert_refused( 429, 'rate_limited', $this->call( $grant ) );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_too_many_answered_calls_in_a_minute_are_refused() {
		$grant = $this->mint();

		if ( 59 === time() % 60 ) {
			sleep( 1 );
		}

		$this->change_grant( $grant['id'], array( 'rate_slot' => (int) floor( time() / 60 ) * 1000 + 60 ) );
		$this->assert_refused( 429, 'rate_limited', $this->call( $grant ) );
		$this->assertSame( 0, (int) $this->grant_row( $grant['id'] )['call_count'] );
	}

	public function test_a_grant_ends_after_too_many_requests() {
		$grant = $this->mint();
		$limit = array(
			'adm_count' => 6000,
			'adm_cap'   => 6000,
		);
		$this->change_grant( $grant['id'], $limit );

		$this->assert_refused( 429, 'admission_limit', $this->call( $grant ) );
		$this->assertSame( 'admission limit', $this->grant_row( $grant['id'] )['end_reason'] );
	}

	public function test_requests_for_unknown_actions_use_up_the_limit_too() {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], array( 'adm_cap' => 5 ) );

		for ( $i = 0; $i < 5; $i++ ) {
			$this->assert_refused( 400, 'unknown_operation', $this->call( $grant, 'no-such-op' ) );
		}

		$this->assert_refused( 429, 'admission_limit', $this->call( $grant, 'no-such-op' ) );
		$this->assert_refused( 409, 'ended', $this->call( $grant, 'no-such-op' ) );
		$this->assertSame( 5, $this->count_rows( 'admissions', $grant['id'] ) );
		$this->assertSame( 0, (int) $this->grant_row( $grant['id'] )['call_count'] );
	}

	public function test_a_request_sent_600_times_more_fills_500_lines_of_the_log_and_no_more() {
		global $wpdb;

		add_filter(
			'trustedlogin/' . AgentSite::NS . '/agent/calls_per_minute',
			static function () {
				return 999;
			}
		);

		$grant  = $this->mint();
		$signed = $this->sign( $grant, 'tl-environment' );
		$this->assert_answered( AgentSite::call( $signed ) );

		$codes = array();
		for ( $i = 0; $i < 600; $i++ ) {
			$codes[] = AgentSite::call( $signed )[1]['code'];
		}

		$events = $this->agent->storage()->table( 'events' );
		$denied = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COUNT( DISTINCT request_id ) AS requests FROM {$events} WHERE grant_id = %s AND kind = 'denied'", $grant['id'] ), ARRAY_A );

		$this->assertSame( array( 'replay' => 600 ), array_count_values( $codes ) );
		$this->assertSame(
			array(
				'n'        => '500',
				'requests' => '500',
			),
			$denied
		);
		$this->assertSame( 100, (int) $this->grant_row( $grant['id'] )['denied_count'] );
	}

	public function test_after_500_refusals_the_log_only_counts_them() {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], array( 'denied_logged' => 500 ) );

		$this->assert_refused( 400, 'unknown_operation', $this->call( $grant, 'no-such-op' ) );
		$this->assertSame( 1, (int) $this->grant_row( $grant['id'] )['denied_count'] );
		$this->assertCount( 0, $this->events( $grant['id'], 'denied' ) );
	}

	public function test_the_vendor_can_end_the_grant() {
		$grant  = $this->mint();
		$answer = $this->call( $grant, 'end', array( 'reason' => 'ticket closed' ) );

		$this->assert_answered( $answer );
		$this->assertTrue( $answer[1]['result']['ended'] );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
		$this->assertSame( 'vendor end', $this->grant_row( $grant['id'] )['end_reason'] );
		$this->assertContains( 'intent', $this->event_names( $grant['id'] ) );
		$this->assertContains( 'end(vendor end)', $this->event_names( $grant['id'] ) );

		$this->assert_refused( 409, 'ended', $this->call( $grant ) );
		$this->assertContains( 'denied(ended)', $this->event_names( $grant['id'] ) );
		$this->assert_refused( 409, 'ended', $this->call( $grant, 'end', array( 'reason' => 'again' ) ) );
	}

	public function test_the_vendor_can_check_a_grant_without_using_it() {
		$grant  = $this->grant_with_agent();
		$grant  = array_merge( $grant, array( 'run_ref' => 'run-1' ) );
		$answer = $this->call( $grant, 'check' );

		$this->assert_answered( $answer );
		$this->assertStringContainsString( '"result":{}', $answer[2] );

		$row = $this->grant_row( $grant['id'] );

		$this->assertSame( array( 'active', 0, 0, 1 ), array( $row['status'], (int) $row['call_count'], (int) $row['last_activity_at'], (int) $row['adm_count'] ) );
		$this->assertSame( '', (string) $row['checkin_state'], 'No run is counted.' );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'], "state = 'running' OR charged = 1" ) );
		$this->assertEqualsCanonicalizing( array( 'grant(granted)', 'check' ), $this->event_names( $grant['id'] ) );
	}

	public function test_a_check_is_refused_as_a_call_is() {
		$grant  = $this->mint();
		$signed = $this->sign( $grant, 'check' );

		$this->assert_answered( AgentSite::call( $signed ) );
		$this->assert_refused( 409, 'replay', AgentSite::call( $signed ) );
		$this->assert_refused( 401, 'unauthorized', $this->call( $grant, 'check', array(), array( 'sign_with' => self::new_key()['secret'] ) ) );
		$this->assert_refused( 403, 'actor_not_allowed', $this->call( $this->mint( array( 'tl-environment' ), array( 'actor_policy' => 'staff' ) ), 'check' ) );

		$this->agent->grants()->pause( $grant['id'], 'customer' );
		$this->assert_refused( 409, 'paused', $this->call( $grant, 'check' ) );
		$this->agent->grants()->end( $grant['id'], 'customer' );
		$this->assert_refused( 409, 'ended', $this->call( $grant, 'check' ) );
	}

	public function test_a_key_with_a_status_nobody_knows_allows_no_call_and_ends_no_grant() {
		$grant = $this->mint();

		$this->cache_keys( $this->key, Keys::UNKNOWN );
		$this->assert_refused( 503, 'keys_unavailable', $this->call( $grant ) );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );

		$this->cache_keys( $this->key );
		$this->assert_answered( $this->call( $grant ) );
	}

	public function test_the_log_keeps_the_start_of_a_long_request_and_its_checksum() {
		$grant = $this->mint();
		$sent  = $this->sign( $grant, 'no-such-op', array(), array( 'body' => '{"input":{"text":"' . str_repeat( 'é', 20000 ) . '"},"operation":"no-such-op"}' ) );

		AgentSite::call( $sent );

		$event = $this->events( $grant['id'], 'denied' )[0];

		$this->assertLessThanOrEqual( 2048, strlen( $event['body'] ) );
		$this->assertGreaterThan( 2000, strlen( $event['body'] ) );
		$this->assertSame( 0, strpos( $sent['body'], $event['body'] ), 'It ends with a whole character.' );
		$this->assertSame( hash( 'sha256', $sent['body'] ), explode( "\n", $event['canonical'] )[11] );
		$this->assertStringContainsString( 'This request was long. The log keeps its first 2 KB', $this->agent->screen()->top_html( array(), '' ) );
	}

	public function test_a_retired_key_works_and_a_revoked_one_ends_the_grant() {
		$grant = $this->mint();

		$this->cache_keys( $this->key, 'retired' );
		$this->assert_answered( $this->call( $grant ) );

		$this->cache_keys( $this->key, 'revoked' );
		$this->assert_refused( 409, 'ended', $this->call( $grant ) );
		$this->assertSame( 'vendor key revoked', $this->grant_row( $grant['id'] )['end_reason'] );
		$this->assertContains( 'denied(ended)', $this->event_names( $grant['id'] ) );
	}

	public function test_a_key_that_is_no_longer_listed_counts_as_revoked() {
		$grant = $this->mint();
		$this->cache_keys( self::new_key() );

		$this->assert_refused( 409, 'ended', $this->call( $grant ) );
		$this->assertSame( 'vendor key revoked', $this->grant_row( $grant['id'] )['end_reason'] );
	}

	public function test_when_the_vendor_has_no_key_list_a_call_is_refused_and_recorded() {
		$grant = $this->mint();

		$this->cache_keys( $this->key, 'active', time() - 700 );
		AgentSite::write( AgentSite::KEY_LIST, null );

		$this->assert_refused( 503, 'keys_unavailable', $this->call( $grant ) );

		// Half a minute passes before the site asks again.
		AgentSite::write( $this->agent->storage()->option( 'keyfetch' ), time() - 10 );
		$this->assert_refused( 503, 'keys_unavailable', $this->call( $grant ) );

		$this->assertSame( array( 'keys_unavailable', 'keys_unavailable' ), wp_list_pluck( $this->events( $grant['id'], 'denied' ), 'result_status' ) );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_a_call_that_arrives_while_another_fetches_the_key_list_is_told_to_try_again() {
		$grant = $this->mint();

		$this->cache_keys( $this->key, 'active', time() - 700 );
		AgentSite::write( $this->agent->storage()->option( 'keyfetch' ), time() );

		$this->assert_refused( 429, 'busy', $this->call( $grant ) );
		$this->assertContains( 'denied(busy)', $this->event_names( $grant['id'] ) );
		$this->assertSame( 0, (int) AgentSite::read( AgentSite::KEY_LIST_SERVED ) );
	}

	public function test_a_call_uses_the_key_list_another_call_just_fetched() {
		$grant = $this->mint();

		$this->cache_keys( $this->key, 'active', time() - 700 );
		AgentSite::write( $this->agent->storage()->option( 'keyfetch' ), time() );

		$this->before_statement(
			'/SET option_value = .*keyfetch/',
			function () {
				$this->cache_keys( $this->key );
			}
		);

		$this->assert_answered( $this->call( $grant ) );
	}

	public function test_a_key_list_is_trusted_for_ten_minutes() {
		$now  = time();
		$list = function ( $generated_at ) use ( $now ) {
			$list = Keys::parse(
				wp_json_encode(
					array(
						'generated_at' => $generated_at,
						'keys'         => array(
							array(
								'id'         => $this->key['id'],
								'public_key' => $this->key['public_key'],
								'status'     => 'active',
							),
						),
					)
				),
				$now
			);

			return array( Keys::trusted( $list, $now + 600 ), Keys::trusted( $list, $now + 601 ) );
		};

		$this->assertSame( array( true, false ), $list( $now ) );
		$this->assertSame( array( true, false ), $list( $now + 60 ), 'Also when the vendor\'s clock is a minute fast.' );
	}

	/**
	 * @dataProvider statements_before_the_operation
	 */
	public function test_a_database_error_before_the_operation_leaves_the_grant_open( $pattern, $operation ) {
		$grant = $this->mint();
		$this->before_statement( $pattern );

		$this->assert_refused( 429, 'busy', $this->call( $grant, $operation ) );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
		$this->assertContains( 'denied(busy)', $this->event_names( $grant['id'] ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'], "state = 'running'" ) );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
		$this->assert_answered( $this->call( $grant, $operation ) );
	}

	public function statements_before_the_operation() {
		return array(
			'count the request' => array( '/SET adm_count = /', 'tl-environment' ),
			'admit the call'    => array( '/^INSERT INTO \S+_admissions /', 'tl-environment' ),
			'charge the call'   => array( '/SET g\.call_count = /', 'tl-environment' ),
			'end the grant'     => array( "/SET status = 'ended'/", 'end' ),
		);
	}

	public function test_a_grant_that_was_paused_and_resumed_before_the_charge_asks_for_a_new_call() {
		$grant = $this->mint();
		$this->before_statement(
			'/SET g\.call_count = /',
			function () use ( $grant ) {
				$this->agent->grants()->pause( $grant['id'], 'customer' );
				$this->agent->grants()->resume( $grant['id'] );
			}
		);

		$this->assert_refused( 429, 'busy', $this->call( $grant ) );
	}

	public function test_a_database_error_at_the_release_is_tried_again() {
		$grant = $this->mint();
		$this->before_statement( "/SET a\.state = 'released'/" );

		$this->assert_answered( $this->call( $grant ) );
		$this->assertContains( 'outcome(released)', $this->event_names( $grant['id'] ) );
	}

	public function test_a_lost_connection_while_a_call_is_admitted_is_not_a_replay() {
		global $wpdb;

		$grant = $this->mint();

		// WordPress connects again and sends the statement a second time.
		$this->before_statement(
			'/^INSERT INTO \S+_admissions /',
			static function ( $query ) use ( $wpdb ) {
				$wpdb->dbh->query( $query );
			}
		);

		$this->assert_refused( 429, 'busy', $this->call( $grant ) );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'], "state = 'running'" ) );
		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'aborted'" ) );
	}

	public function test_the_hourly_job_ends_expired_grants_and_completes_the_log() {
		$expired = $this->mint( array( 'tl-environment' ), array( 'reference' => 'TICKET-EXPIRED' ) );
		$ended   = $this->mint( array( 'tl-environment' ), array( 'reference' => 'TICKET-ENDED' ) );

		$this->change_grant( $expired['id'], array( 'expires_at' => time() - 5 ) );
		$this->change_grant(
			$ended['id'],
			array(
				'status'     => 'ended',
				'end_reason' => 'customer',
				'ended_at'   => time() - 600,
			)
		);

		$this->agent->cron();

		$this->assertSame( 'expired', $this->grant_row( $expired['id'] )['end_reason'] );
		$this->assertContains( 'end(expired)', $this->event_names( $expired['id'] ) );
		$this->assertContains( 'end(customer)', $this->event_names( $ended['id'] ), 'A missing end event is written.' );
		$this->assertSame( $this->grant_row( $ended['id'] )['ended_at'], $this->events( $ended['id'], 'end' )[0]['created_at'], 'It has the time of the end.' );

		$this->assertSame( 1, (int) $this->grant_row( $expired['id'] )['end_emailed'] );
		$this->assertSame( 1, (int) $this->grant_row( $ended['id'] )['end_emailed'] );
		$this->assertStringContainsString( 'TICKET-EXPIRED', implode( ' ', wp_list_pluck( $this->mails, 'message' ) ) );
	}

	public function test_no_call_leaves_a_slot_taken() {
		$grant = $this->mint( array( 'tl-environment', 'sdk-test-write' ) );

		$this->assert_answered( $this->call( $grant ) );
		$this->assert_refused( 503, 'withheld', $this->call( $grant, 'sdk-test-write' ) );
		$this->assert_refused( 400, 'unknown_operation', $this->call( $grant, 'no-such-op' ) );

		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'], "state = 'running'" ) );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
	}
}
