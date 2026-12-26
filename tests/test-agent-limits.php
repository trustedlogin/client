<?php
/**
 * What ends a grant, the email about it, and results that hold a secret.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Registry;
use TrustedLogin\Tests\Helpers\AgentProcess;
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

	/**
	 * Runs code while another connection holds locks on a grant's calls.
	 *
	 * @param string   $grant_id Grant.
	 * @param callable $code     Code.
	 *
	 * @return mixed What the code returns.
	 */
	private function while_calls_are_locked( $grant_id, callable $code ) {
		global $wpdb;

		$admissions = $this->agent->storage()->table( 'admissions' );
		$other      = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );

		$other->query( 'START TRANSACTION' );
		$this->assertNotEmpty( $other->get_col( $other->prepare( "SELECT id FROM {$admissions} WHERE grant_id = %s FOR UPDATE", $grant_id ) ) );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );
		$wpdb->suppress_errors( true );

		try {
			return call_user_func( $code );
		} finally {
			$other->query( 'ROLLBACK' );
			$other->close();
			$wpdb->suppress_errors( false );
			$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = DEFAULT' );
		}
	}

	public function test_ending_the_grant_after_the_last_call_waits_for_no_other_call() {
		$grant = $this->mint( array( 'get-settings' ), array( 'call_cap' => 3 ) );

		$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );
		$this->change_grant( $grant['id'], array( 'call_count' => 3 ) );

		$ended = $this->while_calls_are_locked(
			$grant['id'],
			function () use ( $grant ) {
				return $this->agent->grants()->end_at_cap( $grant['id'] );
			}
		);

		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
		$this->assertTrue( $ended );
	}

	public function test_deleting_old_calls_waits_for_no_running_call() {
		$old     = $this->mint( array( 'get-settings' ) );
		$running = $this->mint( array( 'get-settings' ) );

		foreach ( array( $old, $running ) as $grant ) {
			$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );
		}

		$GLOBALS['wpdb']->update( $this->agent->storage()->table( 'admissions' ), array( 'admitted_at' => time() - 2 * DAY_IN_SECONDS ), array( 'grant_id' => $old['id'] ) );

		$this->while_calls_are_locked(
			$running['id'],
			function () {
				$this->agent->storage()->purge();
			}
		);

		$this->assertSame( 0, $this->count_rows( 'admissions', $old['id'] ) );
		$this->assertSame( 1, $this->count_rows( 'admissions', $running['id'] ) );
	}

	public function test_many_calls_two_at_a_time_all_get_an_answer() {
		$grant     = $this->mint( array( 'get-settings' ) );
		$processes = array( new AgentProcess( 'calls' ), new AgentProcess( 'calls' ) );
		$calls     = 200;

		foreach ( $processes as $process ) {
			$signed = array();
			for ( $i = 0; $i < $calls; $i++ ) {
				$signed[] = $this->sign( $grant, 'get-settings' );
			}
			$process->give( $signed );
		}

		foreach ( $processes as $process ) {
			$this->assertSame(
				array(
					'refused' => array(),
					'errors'  => array(),
				),
				$process->answer()
			);
		}

		$row = $this->grant_row( $grant['id'] );

		$this->assertSame( array( 'active', 2 * $calls ), array( $row['status'], (int) $row['call_count'] ) );
		$this->assertCount( 2 * $calls, $this->events( $grant['id'], 'outcome' ) );
	}

	public function test_the_database_check_passes() {
		$this->assertSame( '', $this->agent->storage()->install( true ) );
	}

	public function test_the_database_check_finds_a_statement_that_does_not_work() {
		$this->before_statement( '/SET g\.call_count = /' );

		$reason = $this->agent->storage()->install( true );

		$this->assertSame( 'The database on this site did not run the statements agent access depends on.', $reason );
		$this->assertSame( $reason, $this->agent->storage()->unavailable_reason() );
		$this->assertFalse( $this->agent->storage()->ready() );
		$this->assertSame( array(), $this->agent->grants()->all(), 'Its own rows are gone.' );
	}

	public function test_a_table_prefix_that_is_too_long_turns_agent_access_off() {
		global $wpdb;

		$storage = $this->agent->storage();
		$prefix  = $wpdb->prefix;

		try {
			$wpdb->prefix = str_repeat( 'p', 64 - strlen( $storage->table( 'admissions' ) ) + strlen( $prefix ) );
			$this->assertTrue( $storage->names_fit() );

			$wpdb->prefix .= 'p';
			$queries       = $wpdb->num_queries;
			$reason        = $storage->install( true );

			$this->assertSame( 'The database table prefix on this site is too long for agent tables.', $reason );
			$this->assertSame( $queries, $wpdb->num_queries, 'It makes no table.' );
		} finally {
			$wpdb->prefix = $prefix;
		}
	}

	public function test_a_failed_database_check_runs_again_after_five_minutes() {
		$storage = $this->agent->storage();
		$grant   = $this->mint( array( 'get-settings' ) );
		$failed  = array(
			'ok'         => false,
			'reason'     => 'The database check failed.',
			'checked_at' => time() - 290,
		);

		update_option( $storage->option( 'agent_status' ), $failed );
		$this->agent->cron();
		$this->assertSame( 'The database check failed.', $storage->unavailable_reason() );

		$failed['checked_at'] = time() - 300;
		update_option( $storage->option( 'agent_status' ), $failed );
		$this->agent->cron();
		$this->assertSame( '', $storage->unavailable_reason() );
		$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );
	}

	public function test_a_site_with_tables_from_a_newer_copy_keeps_them_and_answers() {
		global $wpdb;

		$storage = $this->agent->storage();
		$grants  = $storage->table( 'grants' );
		$grant   = $this->mint( array( 'get-settings' ) );
		$newer   = (string) ( 1 + (int) $storage::SCHEMA_VERSION );

		$wpdb->query( "ALTER TABLE {$grants} MODIFY reference varchar(180) NOT NULL DEFAULT 'newer', ADD from_newer int NOT NULL DEFAULT 7" );
		update_option( $storage->option( 'agent_schema' ), $newer );
		$table = $wpdb->get_row( "SHOW CREATE TABLE {$grants}", ARRAY_N )[1];

		$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );

		$this->agent->cron();
		$this->assertSame( '', $storage->install( true ) );

		$this->assertSame( $newer, get_option( $storage->option( 'agent_schema' ) ) );
		$this->assertSame( $table, $wpdb->get_row( "SHOW CREATE TABLE {$grants}", ARRAY_N )[1] );
		$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );
	}

	public function test_a_site_with_older_tables_answers_after_the_update() {
		global $wpdb;

		$storage = $this->agent->storage();
		$grant   = $this->mint( array( 'get-settings' ) );

		$wpdb->query( "ALTER TABLE {$storage->table( 'events' )} DROP created_us" );
		update_option( $storage->option( 'agent_schema' ), '5' );
		$this->assertSame( 'not_configured', $this->call( $grant, 'get-settings' )[1]['code'] );

		$this->agent->cron();
		$this->assertSame( 200, $this->call( $grant, 'get-settings' )[0] );
		$this->assertSame( $storage::SCHEMA_VERSION, get_option( $storage->option( 'agent_schema' ) ) );
	}

	public function test_the_admin_who_granted_access_gets_one_email_when_it_ends() {
		$customer = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$grant    = $this->mint(
			array( 'get-settings' ),
			array(
				'reference'  => 'TICKET-MAIL',
				'created_by' => $customer,
			)
		);

		$this->agent->grants()->end( $grant['id'], 'customer' );
		$this->agent->cron();

		$this->assertCount( 1, $this->mails );

		$mail = $this->mails[0];

		$this->assertSame( get_userdata( $customer )->user_email, $mail['to'] );
		$this->assertNotSame( get_option( 'admin_email' ), $mail['to'] );
		$this->assertStringContainsString( 'AI agent access', $mail['subject'] );
		$this->assertStringContainsString( 'TICKET-MAIL', $mail['message'] );
		$this->assertStringContainsString( ' ended on ' . wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $this->grant_row( $grant['id'] )['ended_at'] ) . '.', $mail['message'] );
		$this->assertStringContainsString( 'Reason: an administrator of this site ended it', $mail['message'] );
		$this->assertStringContainsString( '0 calls', $mail['message'] );
		$this->assertStringContainsString( 'page=grant-acme-support-access', $mail['message'], 'It says where the call log is.' );

		$this->agent->cron();

		$this->assertCount( 1, $this->mails, 'It is sent once.' );
	}

	public function test_the_end_email_goes_to_the_site_when_the_admin_is_gone() {
		$grant = $this->mint( array( 'get-settings' ), array( 'created_by' => 987654 ) );
		$this->agent->grants()->end( $grant['id'], 'customer' );
		$this->agent->cron();

		$this->assertSame( array( get_option( 'admin_email' ) ), wp_list_pluck( $this->mails, 'to' ) );
	}

	public function test_two_requests_at_once_send_one_end_email() {
		foreach ( array( 'TICKET-1', 'TICKET-2' ) as $reference ) {
			$grant = $this->mint( array( 'get-settings' ), array( 'reference' => $reference ) );
			$this->agent->grants()->end( $grant['id'], 'customer' );
		}

		// Another request takes the first email just before this one does.
		$this->before_statement(
			'/SET end_emailed = 1/',
			static function ( $query ) {
				$GLOBALS['wpdb']->dbh->query( $query );
			}
		);

		$this->assertSame( 1, $this->agent->send_end_emails() );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * @dataProvider namespaces_of_support_users
	 */
	public function test_the_end_email_never_goes_to_a_support_user( $ns ) {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		update_user_option( $user_id, 'tl_' . $ns . '_id', str_repeat( 'a', 32 ), true );
		update_user_option( $user_id, 'tl_' . $ns . '_site_hash', str_repeat( 'b', 32 ), true );

		$grant = $this->mint( array( 'get-settings' ), array( 'created_by' => $user_id ) );
		$this->agent->grants()->end( $grant['id'], 'customer' );
		$this->agent->cron();

		$this->assertSame( array( get_option( 'admin_email' ) ), wp_list_pluck( $this->mails, 'to' ) );
	}

	public function namespaces_of_support_users() {
		return array(
			'this vendor'    => array( 'acme-support' ),
			'another vendor' => array( 'other_vendor' ),
		);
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

	/**
	 * What the result of an action says about a text in it.
	 *
	 * @param string $text Text.
	 *
	 * @return string `sent` or the code of the error.
	 */
	private function outcome_of( $text ) {
		$result = Registry::prepare_output(
			array(
				'output_schema'    => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array( 'note' => array( 'type' => 'string' ) ),
				),
				'max_output_bytes' => 65536,
			),
			array( 'note' => $text )
		);

		return is_wp_error( $result ) ? $result->get_error_code() : 'sent';
	}

	public function test_a_result_with_a_secret_of_the_settings_file_is_withheld() {
		foreach ( array(
			'ACME_SMTP_PASSWORD'        => 'summer123',
			'ACME_LIVE_KEY'             => 'a81Kd0Zq9TfW',
			'ACME_CACHE_KEY'            => 'acme_v2_cache',
			'ACME_MODE_KEY'             => 'production',
			'ACME_STRIPE_PUBLIC_KEY'    => 'pk7Hd02Kq81Zt',
			'ACME_SHORT_SECRET'         => 'abc12',
		) as $name => $value ) {
			defined( $name ) || define( $name, $value );
		}

		$this->assertSame( 'withheld_secret', $this->outcome_of( 'It is summer123.' ) );
		$this->assertSame( 'withheld_secret', $this->outcome_of( 'key=a81Kd0Zq9TfW' ) );

		foreach ( array( 'option acme_v2_cache', 'production', 'pk7Hd02Kq81Zt', 'abc12' ) as $text ) {
			$this->assertSame( 'sent', $this->outcome_of( $text ), 'Many constants hold a name or a public key, and a short value is in ordinary text.' );
		}
	}

	public function test_a_secret_in_base64_is_found_wherever_it_is_in_the_text() {
		defined( 'ACME_API_SECRET' ) || define( 'ACME_API_SECRET', "q?>8~z\xc3\xbfK2w~?" );

		for ( $before = 0; $before < 7; $before++ ) {
			$encoded = base64_encode( str_repeat( 'x', $before ) . ACME_API_SECRET . ' and more' );

			$this->assertSame( 'withheld_secret', $this->outcome_of( $encoded ), "After {$before} characters." );
			$this->assertSame( 'withheld_secret', $this->outcome_of( strtr( $encoded, '+/', '-_' ) ), "For an address, after {$before} characters." );
		}

		$this->assertSame( 'sent', $this->outcome_of( base64_encode( 'nothing to see here, only text' ) ) );
	}

	public function test_the_vendor_can_only_keep_the_log_for_longer() {
		$ended = function ( $days ) {
			$grant = $this->mint();
			$this->agent->grants()->end( $grant['id'], 'customer' );
			$this->change_grant( $grant['id'], array( 'ended_at' => time() - $days * DAY_IN_SECONDS ) );

			return $grant['id'];
		};
		$days  = 1;
		add_filter(
			'trustedlogin/acme-support/agent/retention_days',
			static function () use ( &$days ) {
				return $days;
			}
		);

		$recent = $ended( 89 );
		$old    = $ended( 91 );

		$days = 100;
		$this->agent->storage()->purge();
		$this->assertNotEmpty( $this->grant_row( $old ) );

		$days = 1;
		$this->agent->storage()->purge();
		$this->assertNotEmpty( $this->grant_row( $recent ) );
		$this->assertEmpty( $this->grant_row( $old ) );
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
