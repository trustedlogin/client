<?php
/**
 * What ends a grant, the email about it, and results that hold a secret.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Registry;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Counting calls, the end email and withheld results.
 *
 * @group agent
 */
class TrustedLoginAgentLimitsTest extends AgentTestCase {

	public function test_the_last_call_is_counted_in_one_statement_and_ends_the_grant() {
		global $wpdb;

		$grant   = $this->mint( array( 'get-settings' ), array( 'call_cap' => 1 ) );
		$queries = array();

		// Some database proxies forget session variables between statements.
		$forget_session = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;

			return preg_replace( '/SELECT\s+@tl_agent_call_count/i', 'SELECT NULL', $query );
		};

		add_filter( 'query', $forget_session );
		list( $status, $answer ) = $this->call( $grant, 'get-settings' );
		remove_filter( 'query', $forget_session );

		$this->assertSame( 200, $status );
		$this->assertTrue( $answer['ok'], 'The last call returns its result.' );

		$row = $this->grant_row( $grant['id'] );

		$this->assertSame( 'ended', $row['status'] );
		$this->assertSame( 'call cap', $row['end_reason'] );
		$this->assertSame( 1, (int) $row['call_count'] );

		$admissions = $this->agent->storage()->table( 'admissions' );
		$charge     = '/SET g\.call_count = g\.call_count \+ 1.*a\.charged = 1.*a\.slot = /s';

		$this->assertSame( array(), preg_grep( '/@tl_agent/i', $queries ), 'No statement uses a session variable.' );
		$this->assertSame( array(), preg_grep( '/^UPDATE\s+' . $admissions . '\s+SET\s+slot\s*=/i', $queries ), 'The slot is not recorded separately.' );
		$this->assertCount( 1, preg_grep( $charge, $queries ), 'One statement counts the call and records its slot.' );

		$admission = $wpdb->get_row( $wpdb->prepare( "SELECT charged, slot, state FROM {$admissions} WHERE grant_id = %s", $grant['id'] ), ARRAY_A );

		$this->assertSame( 1, (int) $admission['charged'] );
		$this->assertContains( (int) $admission['slot'], array( 1, 2 ) );
		$this->assertSame( 'released', $admission['state'] );

		list( $status, $answer ) = $this->call( $grant, 'get-settings' );

		$this->assertSame( 409, $status );
		$this->assertSame( 'ended', $answer['code'], 'The next call is refused.' );
	}

	public function test_a_grant_with_calls_left_stays_active() {
		$grant = $this->mint( array( 'get-settings' ), array( 'call_cap' => 3 ) );

		$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
		$this->assertSame( 1, (int) $this->grant_row( $grant['id'] )['call_count'] );
	}

	public function test_the_database_check_passes() {
		$this->assertSame( '', $this->agent->storage()->install( true ) );
	}

	public function test_the_admin_who_granted_access_gets_one_email_when_it_ends() {
		$grant = $this->mint( array( 'get-settings' ), array( 'reference' => 'TICKET-MAIL' ) );

		$this->agent->grants()->end( $grant['id'], 'customer' );
		$this->agent->cron();

		$this->assertCount( 1, $this->mails );

		$mail = $this->mails[0];

		$this->assertSame( get_userdata( 1 )->user_email, $mail['to'] );
		$this->assertStringContainsString( 'AI agent access', $mail['subject'] );
		$this->assertStringContainsString( 'TICKET-MAIL', $mail['message'] );
		$this->assertStringContainsString( 'Reason: ended by an administrator of this site', $mail['message'] );
		$this->assertStringContainsString( '0 calls', $mail['message'] );
		$this->assertStringContainsString( 'page=grant-acme-support-access', $mail['message'], 'It says where the call log is.' );

		$this->agent->cron();

		$this->assertCount( 1, $this->mails, 'It is sent once.' );
	}

	public function test_a_result_that_holds_a_salt_is_withheld() {
		$grant = $this->mint( array( 'sdk-test-salt' ) );

		// The process that runs the call has a salt; this one has the placeholder of the test settings.
		list( $status, $answer, $body ) = $this->call_at_once( array( $this->sign( $grant, 'sdk-test-salt' ) ) )[0];

		$this->assertSame( 503, $status );
		$this->assertSame( 'withheld', $answer['code'] );
		$this->assertStringNotContainsString( 'result', $body );
		$this->assertContains( 'outcome(withheld:withheld_secret)', $this->event_names( $grant['id'] ) );
	}

	public function test_an_ordinary_result_is_returned() {
		$operation = array(
			'output_schema'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array( 'note' => array( 'type' => 'string' ) ),
			),
			'max_output_bytes' => 65536,
		);

		$this->assertSame( 'PHP 8.2, WordPress 6.9', Registry::prepare_output( $operation, array( 'note' => 'PHP 8.2, WordPress 6.9' ) )['value']->note );
	}
}
