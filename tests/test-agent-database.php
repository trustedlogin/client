<?php
/**
 * The statements that decide about a call, and what happens to a call when the database lets it down.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Route;
use TrustedLogin\Tests\Helpers\AgentProcess;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Agent access uses no transactions. Whether a call goes on depends on how many rows one statement changed, so each
 * condition in those statements has a test. The statements are the ones a real call sent.
 *
 * @group agent
 */
class TrustedLoginAgentDatabaseTest extends AgentTestCase {

	/** What each statement of a call looks like. */
	const STATEMENTS = array(
		'count the request'   => '/SET adm_count = /',
		'admit the call'      => '/^INSERT INTO \S+_admissions /',
		'take a slot'         => "/_slots SET holder = '[0-9a-f]/",
		'charge the call'     => '/SET g\.call_count = /',
		'record the start'    => "/^INSERT INTO \S+_events.*'intent'/s",
		'release the result'  => "/SET a\.state = 'released'/",
		'record the end'      => "/^INSERT INTO \S+_events.*'outcome'/s",
		'free the slot'       => "/_slots SET holder = ''/",
	);

	public function tearDown(): void {
		global $wpdb;

		$wpdb->query( 'SET autocommit = 1' );
		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}tl_test_replica" );

		parent::tearDown();
	}

	/**
	 * Makes a call and keeps the statements it sent.
	 *
	 * @param array $grant Grant.
	 *
	 * @return array{0: string[], 1: string} Statements by name, and the ID of the admission.
	 */
	private function call_and_keep_statements( array $grant ) {
		$kept   = array();
		$listen = static function ( $query ) use ( &$kept ) {
			foreach ( self::STATEMENTS as $name => $pattern ) {
				if ( ! isset( $kept[ $name ] ) && preg_match( $pattern, $query ) ) {
					$kept[ $name ] = $query;
				}
			}

			return $query;
		};

		add_filter( 'query', $listen );
		$this->assert_answered( $this->call( $grant ) );
		remove_filter( 'query', $listen );

		$this->assertSame( array_keys( self::STATEMENTS ), array_keys( $kept ), 'A call sends each statement, in this order.' );

		preg_match( "/holder = '([0-9a-f]{32})'/", $kept['take a slot'], $match );

		return array( $kept, $match[1] );
	}

	/**
	 * Sends a statement to the database.
	 *
	 * @param string $sql Statement.
	 *
	 * @return int|bool Rows it changed.
	 */
	private function send( $sql ) {
		return $GLOBALS['wpdb']->query( $sql );
	}

	/**
	 * Changes the row of an admission.
	 *
	 * @param string $id      Admission.
	 * @param array  $changes Columns.
	 */
	private function change_admission( $id, array $changes ) {
		$GLOBALS['wpdb']->update( $this->agent->storage()->table( 'admissions' ), $changes, array( 'id' => $id ) );
	}

	/**
	 * The time a statement compares a column with.
	 *
	 * @param string $sql    Statement.
	 * @param string $column Column.
	 *
	 * @return int
	 */
	private static function time_in( $sql, $column ) {
		preg_match( '/' . preg_quote( $column, '/' ) . ' > (\d+)/', $sql, $match );

		return (int) $match[1];
	}

	public function test_a_request_is_counted_only_while_the_grant_allows_it() {
		$grant             = $this->mint();
		list( $statement ) = $this->call_and_keep_statements( $grant );

		$sql    = $statement['count the request'];
		$now    = self::time_in( $sql, 'expires_at' );
		$minute = (int) floor( $now / 60 );
		$ready  = array(
			'status'             => 'active',
			'expires_at'         => $now + 1,
			'inactivity_seconds' => 1800,
			'last_activity_at'   => $now - 1799,
			'blog_id'            => get_current_blog_id(),
			'adm_count'          => 9,
			'adm_cap'            => 10,
			'adm_slot'           => $minute * 1000 + 59,
		);

		$this->change_grant( $grant['id'], $ready );
		$this->assertSame( 1, $this->send( $sql ) );
		$this->assertSame( 0, $this->send( $sql ), 'That was the last one.' );
		$this->assertSame( array( '10', (string) ( $minute * 1000 + 60 ) ), array_values( array_intersect_key( $this->grant_row( $grant['id'] ), array_flip( array( 'adm_count', 'adm_slot' ) ) ) ) );

		foreach ( array(
			'paused'                  => array( 'status' => 'paused' ),
			'ended'                   => array( 'status' => 'ended' ),
			'expired'                 => array( 'expires_at' => $now ),
			'not used for too long'   => array( 'last_activity_at' => $now - 1800 ),
			'of another site'         => array( 'blog_id' => get_current_blog_id() + 1 ),
			'out of requests'         => array( 'adm_count' => 10 ),
			'used too often a minute' => array( 'adm_slot' => $minute * 1000 + 60 ),
		) as $why => $change ) {
			$this->change_grant( $grant['id'], array_merge( $ready, $change ) );
			$this->assertSame( 0, $this->send( $sql ), $why );
		}

		$this->change_grant( $grant['id'], array_merge( $ready, array( 'last_activity_at' => 0 ) ) );
		$this->assertSame( 1, $this->send( $sql ), 'It was never used.' );

		$this->change_grant( $grant['id'], array_merge( $ready, array( 'adm_slot' => ( $minute - 1 ) * 1000 + 60 ) ) );
		$this->assertSame( 1, $this->send( $sql ), 'A new minute starts at 1.' );
		$this->assertSame( (string) ( $minute * 1000 + 1 ), $this->grant_row( $grant['id'] )['adm_slot'] );
	}

	public function test_a_call_is_charged_once_and_only_while_the_grant_allows_it() {
		$grant                  = $this->mint();
		list( $statement, $id ) = $this->call_and_keep_statements( $grant );

		$sql = $statement['charge the call'];
		preg_match( '/<> (\d+) OR/', $sql, $match );

		$minute  = (int) $match[1];
		$ready   = array(
			'status'     => 'active',
			'epoch'      => 1,
			'call_count' => 9,
			'call_cap'   => 10,
			'rate_slot'  => $minute * 1000 + 59,
		);
		$running = array(
			'state'   => 'running',
			'charged' => 0,
			'slot'    => 0,
		);

		$this->change_grant( $grant['id'], $ready );
		$this->change_admission( $id, $running );
		$this->assertSame( 2, $this->send( $sql ), 'The grant and the admission.' );
		$this->assertSame( array( '10', (string) ( $minute * 1000 + 60 ) ), array( $this->grant_row( $grant['id'] )['call_count'], $this->grant_row( $grant['id'] )['rate_slot'] ) );
		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], 'charged = 1 AND slot = 1' ) );

		$this->change_grant( $grant['id'], $ready );
		$this->assertSame( 0, $this->send( $sql ), 'It is already charged.' );

		foreach ( array(
			'paused'                       => array( array( 'status' => 'paused' ), array() ),
			'ended'                        => array( array( 'status' => 'ended' ), array() ),
			'paused and resumed'           => array( array( 'epoch' => 3 ), array() ),
			'out of calls'                 => array( array( 'call_count' => 10 ), array() ),
			'used too often a minute'      => array( array( 'rate_slot' => $minute * 1000 + 60 ), array() ),
			'the admission is not running' => array( array(), array( 'state' => 'aborted' ) ),
		) as $why => $change ) {
			$this->change_grant( $grant['id'], array_merge( $ready, $change[0] ) );
			$this->change_admission( $id, array_merge( $running, $change[1] ) );
			$this->assertSame( 0, $this->send( $sql ), $why );
		}
	}

	public function test_a_result_is_released_once_and_only_while_the_grant_allows_it() {
		$grant                  = $this->mint();
		list( $statement, $id ) = $this->call_and_keep_statements( $grant );

		$sql     = $statement['release the result'];
		$now     = self::time_in( $sql, 'g.expires_at' );
		$ready   = array(
			'status'             => 'active',
			'epoch'              => 1,
			'expires_at'         => $now + 1,
			'inactivity_seconds' => 1800,
			'last_activity_at'   => $now - 1799,
		);
		$running = array(
			'state'       => 'running',
			'charged'     => 1,
			'deadline_at' => $now + 1,
		);

		$this->change_grant( $grant['id'], $ready );
		$this->change_admission( $id, $running );
		$this->assertSame( 0, $this->send( $sql ), 'The call gave its slot back.' );

		$this->assertSame( 1, $this->send( $statement['take a slot'] ) );
		$this->assertSame( 0, $this->send( $statement['take a slot'] ), 'The slot is taken.' );
		$this->assertSame( 1, $this->send( $sql ) );
		$this->assertSame( 0, $this->send( $sql ), 'It is already released.' );

		foreach ( array(
			'paused'                => array( array( 'status' => 'paused' ), array() ),
			'ended'                 => array( array( 'status' => 'ended' ), array() ),
			'paused and resumed'    => array( array( 'epoch' => 3 ), array() ),
			'expired'               => array( array( 'expires_at' => $now ), array() ),
			'not used for too long' => array( array( 'last_activity_at' => $now - 1800 ), array() ),
			'withheld before'       => array( array(), array( 'state' => 'withheld' ) ),
			'not charged'           => array( array(), array( 'charged' => 0 ) ),
			'too late'              => array( array(), array( 'deadline_at' => $now ) ),
		) as $why => $change ) {
			$this->change_grant( $grant['id'], array_merge( $ready, $change[0] ) );
			$this->change_admission( $id, array_merge( $running, $change[1] ) );
			$this->assertSame( 0, $this->send( $sql ), $why );
		}
	}

	/**
	 * Sends statements at the same moment, each from a process of its own.
	 *
	 * @param string   $grant_id   Grant that all of them change. Its row is locked until every process waits for it.
	 * @param string[] $statements Statements.
	 *
	 * @return array[] Answers.
	 */
	private function send_at_once( $grant_id, array $statements ) {
		global $wpdb;

		$grants    = $this->agent->storage()->table( 'grants' );
		$processes = array();

		foreach ( $statements as $i => $sql ) {
			$processes[ $i ] = new AgentProcess( 'sql' );
		}

		$wpdb->query( 'START TRANSACTION' );
		$wpdb->query( $wpdb->prepare( "SELECT id FROM {$grants} WHERE id = %s FOR UPDATE", $grant_id ) );

		foreach ( $statements as $i => $sql ) {
			$processes[ $i ]->give( array( 'sql' => $sql ) );
		}

		$give_up_at = microtime( true ) + 20;

		do {
			usleep( 20000 );
			$waiting = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE INFO LIKE %s', 'UPDATE ' . $wpdb->esc_like( $grants ) . '%' ) );
		} while ( count( $statements ) > $waiting && microtime( true ) < $give_up_at );

		$wpdb->query( 'COMMIT' );
		$this->assertSame( count( $statements ), $waiting, 'All of them waited for the same row.' );

		$answers = array();

		foreach ( $processes as $process ) {
			$answers[] = $process->answer();
		}

		$this->assertSame( array( '' ), array_values( array_unique( wp_list_pluck( $answers, 'error' ) ) ) );

		return $answers;
	}

	public function test_8_requests_at_once_get_the_3_that_are_left() {
		$grant             = $this->mint();
		list( $statement ) = $this->call_and_keep_statements( $grant );

		$left = array(
			'adm_count' => 0,
			'adm_cap'   => 3,
			'adm_slot'  => 0,
		);
		$this->change_grant( $grant['id'], $left );

		$answers = $this->send_at_once( $grant['id'], array_fill( 0, 8, $statement['count the request'] ) );

		$this->assertSame( 3, array_sum( wp_list_pluck( $answers, 'changed' ) ) );
		$this->assertSame( 3, (int) $this->grant_row( $grant['id'] )['adm_count'] );
	}

	public function test_8_calls_at_once_are_charged_for_the_3_that_are_left() {
		global $wpdb;

		$grant                  = $this->mint();
		list( $statement, $id ) = $this->call_and_keep_statements( $grant );

		$left = array(
			'call_count' => 0,
			'call_cap'   => 3,
			'rate_slot'  => 0,
		);
		$this->change_grant( $grant['id'], $left );

		$charges = array();

		for ( $i = 0; $i < 8; $i++ ) {
			$new = Codec::random_id();
			$wpdb->insert(
				$this->agent->storage()->table( 'admissions' ),
				array(
					'id'        => $new,
					'grant_id'  => $grant['id'],
					'nonce_key' => 'test:' . $new,
					'epoch'     => 1,
				)
			);
			$charges[] = str_replace( $id, $new, $statement['charge the call'] );
		}

		$answers = $this->send_at_once( $grant['id'], $charges );

		$this->assertSame( array( 3, 5 ), array( count( wp_list_filter( $answers, array( 'changed' => 2 ) ) ), count( wp_list_filter( $answers, array( 'changed' => 0 ) ) ) ) );
		$this->assertSame( 3, (int) $this->grant_row( $grant['id'] )['call_count'] );
		$this->assertSame( 3, $this->count_rows( 'admissions', $grant['id'], "charged = 1 AND id <> '{$id}'" ) );
	}

	public function test_a_request_sent_8_times_at_once_runs_once() {
		$grant   = $this->mint();
		$answers = $this->call_at_once( array_fill( 0, 8, $this->sign( $grant, 'tl-environment' ) ) );
		$codes   = array_count_values(
			array_map(
				static function ( $answer ) {
					return isset( $answer[1]['code'] ) ? $answer[1]['code'] : 'answered';
				},
				$answers
			)
		);
		ksort( $codes );

		$this->assertSame(
			array(
				'answered' => 1,
				'replay'   => 7,
			),
			$codes
		);
		$this->assertSame( 1, (int) $this->grant_row( $grant['id'] )['call_count'] );
		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'] ) );
	}

	/**
	 * WordPress connects again after a lost connection and sends the statement a second time.
	 *
	 * @dataProvider lost_connections
	 */
	public function test_a_lost_connection_never_gives_a_result_that_was_not_released( $statement, $is_done ) {
		global $wpdb;

		// One for all cases: MySQL can refuse a new connection right after it closed another one.
		static $other = null;

		$grant = $this->mint();
		$lost  = 0;
		$other = $other ? $other : new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );

		$this->before_statement(
			self::STATEMENTS[ $statement ],
			static function ( $query ) use ( $wpdb, $other, $is_done, &$lost ) {
				if ( $is_done ) {
					$wpdb->dbh->query( $query );
				}

				$lost = $wpdb->dbh->thread_id;
				$other->dbh->query( "KILL {$lost}" );
			}
		);

		// PHP warns about the lost connection, and PHPUnit makes an exception of each warning.
		$phpunit = set_error_handler(
			static function ( $level, $message, ...$where ) use ( &$phpunit ) {
				return 0 === strpos( $message, 'mysqli_' ) || $phpunit( $level, $message, ...$where );
			}
		);

		try {
			$answer = $this->call( $grant );
		} finally {
			restore_error_handler();
		}

		$row     = $this->grant_row( $grant['id'] );
		$events  = $this->event_names( $grant['id'] );
		$charged = $this->count_rows( 'admissions', $grant['id'], 'charged = 1' );

		$this->assertNotSame( 0, $lost );
		$this->assertNotSame( $lost, $wpdb->dbh->thread_id, 'WordPress connected again.' );

		if ( 200 === $answer[0] ) {
			$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'released' AND charged = 1" ) );
			$this->assertContains( 'intent', $events );
			$this->assertContains( 'outcome(released)', $events );
		} else {
			$this->assertNotContains( $answer[1]['code'], array( 'ended', 'replay' ), 'The vendor may try again.' );
			$this->assertNotContains( 'outcome(released)', $events );
			$this->assertNotEmpty( preg_grep( '/^(denied|outcome)\(/', $events ), 'The log says that nothing was sent.' );
		}

		$this->assertSame( array( 'active', $charged ), array( $row['status'], (int) $row['call_count'] ) );
		$this->assertGreaterThanOrEqual( $this->count_rows( 'admissions', $grant['id'] ), (int) $row['adm_count'] );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'], "state = 'running'" ) );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
		$this->assert_answered( $this->call( $grant ) );
	}

	public function lost_connections() {
		$cases = array();

		foreach ( array_keys( self::STATEMENTS ) as $statement ) {
			$cases[ "before the database can {$statement}" ]        = array( $statement, false );
			$cases[ "after the statement that should {$statement}" ] = array( $statement, true );
		}

		return $cases;
	}

	public function test_a_process_that_dies_before_the_call_is_admitted_leaves_a_counted_request() {
		$grant = $this->mint();

		$this->before_statement(
			self::STATEMENTS['admit the call'],
			static function () {
				throw new RuntimeException( 'The process died.' );
			}
		);

		try {
			$this->call( $grant );
			$this->fail( 'The call went on.' );
		} catch ( RuntimeException $exception ) {
			$this->assertSame( 'The process died.', $exception->getMessage() );
		}

		wp_set_current_user( 1 );

		$this->assertSame( 1, (int) $this->grant_row( $grant['id'] )['adm_count'] );
		$this->assertSame( 0, $this->count_rows( 'admissions', $grant['id'] ) );
		$this->assert_answered( $this->call( $grant ) );
	}

	/**
	 * Lets reads of the grants come from a copy that lags behind, as a read replica can.
	 */
	private function read_grants_from_a_copy() {
		global $wpdb;

		$grants = $this->agent->storage()->table( 'grants' );
		$copy   = $wpdb->prefix . 'tl_test_replica';

		$wpdb->query( "CREATE TABLE {$copy} LIKE {$grants}" );
		$wpdb->query( "INSERT INTO {$copy} SELECT * FROM {$grants}" );

		add_filter(
			'query',
			static function ( $query ) use ( $grants, $copy ) {
				return 0 === strpos( $query, 'SELECT' ) ? str_replace( $grants, $copy, $query ) : $query;
			}
		);
	}

	public function test_a_database_that_reads_an_old_row_gives_no_result_after_end() {
		$grant = $this->mint();

		$this->read_grants_from_a_copy();
		$this->agent->grants()->end( $grant['id'], 'customer' );

		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'], 'This site still reads the old row.' );

		$answer = $this->call( $grant );

		$this->assertFalse( $answer[1]['ok'] );
		$this->assertCount( 0, $this->events( $grant['id'], 'intent' ), 'The action did not run.' );
	}

	public function test_a_database_that_reads_an_old_row_gives_no_result_when_access_ends_during_a_call() {
		$grant = $this->mint();

		$this->read_grants_from_a_copy();
		$this->before_statement(
			self::STATEMENTS['release the result'],
			function () use ( $grant ) {
				$this->agent->grants()->end( $grant['id'], 'customer' );
			}
		);

		$this->assert_refused( 503, 'withheld', $this->call( $grant ) );
		$this->assertContains( 'outcome(withheld:withheld)', $this->event_names( $grant['id'] ) );
	}

	public function test_a_grant_that_cannot_be_read_after_an_error_is_not_called_ended() {
		$grant = $this->mint();

		// The admission fails, and so does the read of the grant after it.
		$this->before_statement( '/^INSERT INTO \S+_admissions /' );
		$this->before_statement(
			'/^THE DATABASE CANCELS THIS$/',
			function () use ( $grant ) {
				$this->before_statement( "/^SELECT \* FROM \S+_grants WHERE id = '{$grant['id']}'/" );
			}
		);

		$this->assert_refused( 429, 'busy', $this->call( $grant ) );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
		$this->assert_answered( $this->call( $grant ) );
	}

	public function test_an_object_cache_with_old_values_gives_no_result_after_a_revoke() {
		$grant = $this->grant_with_agent();
		$call  = array_merge( $grant, array( 'run_ref' => 'run-1' ) );

		$this->assert_answered( $this->call( $call ) );

		$old = clone $GLOBALS['wp_object_cache'];
		$this->client->revoke_access( 'all' );
		$GLOBALS['wp_object_cache'] = $old;

		$this->assertNotFalse( $this->support()->get_first(), 'The cache still has the support login.' );
		$this->assert_refused( 409, 'ended', $this->call( $call ) );
	}

	public function test_agent_access_is_off_when_a_table_cannot_change_with_another_in_one_statement() {
		global $wpdb;

		$grant   = $this->mint();
		$storage = $this->agent->storage();

		$wpdb->query( "ALTER TABLE {$storage->table( 'slots' )} ENGINE = MyISAM" );

		$this->assertStringContainsString( 'InnoDB', $storage->install( true ) );
		$this->assertFalse( $storage->available(), 'The Grant page does not offer it.' );
		$this->assert_refused( 503, 'not_configured', $this->call( $grant ) );

		$wpdb->query( "ALTER TABLE {$storage->table( 'slots' )} ENGINE = InnoDB" );

		$this->assertSame( '', $storage->install( true ) );
		$this->assert_answered( $this->call( $grant ) );
	}

	public function test_agent_access_is_off_when_a_statement_is_not_saved_on_its_own() {
		global $wpdb;

		$grant  = $this->mint();
		$before = $this->grant_row( $grant['id'] );

		$wpdb->query( 'SET autocommit = 0' );

		$this->assert_refused( 503, 'not_configured', $this->call( $grant ) );
		$this->assertStringContainsString( 'autocommit', $this->agent->storage()->install( true ) );

		$this->assertSame( $before, $this->grant_row( $grant['id'] ) );

		$wpdb->query( 'COMMIT' );
		$wpdb->query( 'SET autocommit = 1' );

		$this->assertSame( '', $this->agent->storage()->install( true ) );
		$this->assert_answered( $this->call( $grant ) );
	}

	/**
	 * Leaves both slots of a grant to calls that never finished.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $seconds  How long ago they started.
	 */
	private function leave_slots_taken( $grant_id, $seconds ) {
		global $wpdb;

		$storage = $this->agent->storage();

		foreach ( Route::SLOTS as $slot ) {
			$id = Codec::random_id();

			$wpdb->insert(
				$storage->table( 'admissions' ),
				array(
					'id'          => $id,
					'grant_id'    => $grant_id,
					'nonce_key'   => 'test:' . $id,
					'epoch'       => 1,
					'admitted_at' => time() - $seconds,
					'deadline_at' => time() + 60,
					'charged'     => 1,
				)
			);
			$wpdb->update(
				$storage->table( 'slots' ),
				array( 'holder' => $id ),
				array(
					'grant_id' => $grant_id,
					'slot'     => $slot,
				)
			);
		}
	}

	public function test_a_slot_that_was_never_given_back_is_taken_after_ten_minutes_and_the_third_time_pauses_the_grant() {
		$grant = $this->mint();

		$this->leave_slots_taken( $grant['id'], 590 );
		$this->assert_refused( 429, 'busy', $this->call( $grant ) );

		foreach ( array( 1, 2 ) as $time ) {
			$this->leave_slots_taken( $grant['id'], 601 );
			$this->assert_answered( $this->call( $grant ) );
		}

		$this->leave_slots_taken( $grant['id'], 601 );
		$this->assert_refused( 409, 'paused', $this->call( $grant ) );
		$this->assertContains( 'pause(reclaims)', $this->event_names( $grant['id'] ) );

		// The customer resumes it, and the count starts again.
		$this->assertTrue( $this->agent->grants()->resume( $grant['id'] ) );

		foreach ( array( 1, 2 ) as $time ) {
			$this->leave_slots_taken( $grant['id'], 601 );
			$this->assert_answered( $this->call( $grant ) );
		}

		$this->leave_slots_taken( $grant['id'], 601 );
		$this->assert_refused( 409, 'paused', $this->call( $grant ) );
	}
}
