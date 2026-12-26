<?php
/**
 * What operation code can't do to the site, to the call or to the answer.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Guard;
use TrustedLogin\Tests\Helpers\AgentProcess;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Runs operations with mistakes in them.
 *
 * @group agent
 */
class TrustedLoginAgentGuardTest extends AgentTestCase {

	/**
	 * Calls an operation that stops PHP, in a process of its own.
	 *
	 * @param array  $grant Grant.
	 * @param string $how   How it stops.
	 *
	 * @return string What the request printed.
	 */
	private function call_that_stops( array $grant, $how ) {
		$process = new AgentProcess( 'call' );
		$process->give( $this->sign( $grant, 'sdk-test-stop', array( 'how' => $how ) ) );

		return $process->output();
	}

	/**
	 * Adds an operation to the vendor's plugin and grants it.
	 *
	 * @param callable $execute What it does. Returns the text of its answer.
	 *
	 * @return array Grant.
	 */
	private function grant_operation( callable $execute ) {
		$added = $this->agent->registry()->register(
			'mistake',
			array(
				'label'         => 'Has a mistake in it',
				'output_schema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array( 'text' => array( 'type' => 'string' ) ),
				),
				'permission'    => '__return_true',
				'execute'       => static function () use ( $execute ) {
					return array( 'text' => (string) call_user_func( $execute ) );
				},
			)
		);

		$this->assertTrue( $added );

		return $this->mint( array( 'mistake' ) );
	}

	/**
	 * Creates another site on the network, for the length of a test.
	 *
	 * @param callable $test Test. Gets the site's ID.
	 */
	private function with_another_site( callable $test ) {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network.' );
		}

		$site = self::factory()->blog->create();

		try {
			call_user_func( $test, $site );
		} finally {
			wp_delete_site( $site );
		}
	}

	public function test_an_operation_that_switches_to_another_site_is_refused_on_its_own_site() {
		$this->with_another_site(
			function ( $site ) {
				$goes_on = false;
				$grant   = $this->grant_operation(
					static function () use ( $site, &$goes_on ) {
						switch_to_blog( $site );
						$goes_on = true;

						return get_option( 'blogname' );
					}
				);

				$answer = $this->call( $grant, 'mistake' );

				$this->assertFalse( $goes_on, 'It reads nothing from the other site.' );

				$this->assertSame( array( 1, 0 ), array( get_current_blog_id(), count( $GLOBALS['_wp_switched_stack'] ) ) );
				$this->assertSame( array( 503, 'withheld' ), array( $answer[0], $answer[1]['code'] ), 'The grant is open, so the call is not refused as ended.' );
				$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
				$this->assertContains( 'outcome(withheld:guard:switch_blog)', $this->event_names( $grant['id'] ) );
				$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'withheld'" ) );
				$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
			}
		);
	}

	public function test_an_operation_that_hides_a_refused_switch_returns_nothing() {
		$this->with_another_site(
			function ( $site ) {
				$grant = $this->grant_operation(
					static function () use ( $site ) {
						try {
							switch_to_blog( $site );
						} catch ( Exception $e ) {
							$GLOBALS['wpdb']->set_blog_id( 1 );
						}

						return 'from another site';
					}
				);

				$this->assertSame( 503, $this->call( $grant, 'mistake' )[0] );
				$this->assertContains( 'outcome(withheld:guard:switch_blog)', $this->event_names( $grant['id'] ) );
			}
		);
	}

	public function test_an_operation_may_read_the_details_of_its_own_site() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Needs a network.' );
		}

		$grant = $this->grant_operation(
			static function () {
				wp_cache_delete( 1, 'site-details' );

				// WordPress switches to the site it is on.
				return get_site( 1 )->blogname;
			}
		);

		$answer = $this->call( $grant, 'mistake' );

		$this->assertSame( 200, $answer[0], $answer[2] );
		$this->assertSame( get_option( 'blogname' ), $answer[1]['result']['text'] );
	}

	/**
	 * Calls the operation with a mistake.
	 *
	 * @param array $grant Grant.
	 *
	 * @return array{0: array, 1: string} The answer, and what the site printed besides it.
	 */
	private function call_and_listen( array $grant ) {
		ob_start();
		$answer = $this->call( $grant, 'mistake' );

		return array( $answer, ob_get_clean() );
	}

	/**
	 * Transients in the database: name and value of each row.
	 *
	 * @return array
	 */
	private function transients() {
		global $wpdb;

		$rows = $wpdb->get_results( "SELECT option_name AS name, option_value AS value FROM {$wpdb->options} WHERE option_name LIKE '%\_transient\_%acme%' ORDER BY option_name", ARRAY_A );

		if ( is_multisite() ) {
			$rows = array_merge( $rows, $wpdb->get_results( "SELECT meta_key AS name, meta_value AS value FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%\_transient\_%acme%' ORDER BY meta_key", ARRAY_A ) );
		}

		return wp_list_pluck( $rows, 'value', 'name' );
	}

	public function test_an_operation_that_uses_transients_answers_and_changes_none() {
		// The first two are over, the last two are not.
		foreach ( array( 'acme_old', 'acme_new' ) as $name ) {
			$left = 'acme_old' === $name ? -10 : HOUR_IN_SECONDS;
			set_transient( $name, "It's stored", $left );
			set_site_transient( $name, "It's stored", $left );
		}

		wp_cache_flush();

		$before = $this->transients();
		$grant  = $this->grant_operation(
			static function () {
				$read = array( get_transient( 'acme_old' ), get_site_transient( 'acme_old' ), get_transient( 'acme_new' ), get_site_transient( 'acme_new' ) );

				foreach ( array( 'acme_old', 'acme_new', 'acme_none' ) as $name ) {
					set_transient( $name, "It's new, WHERE `option_name` = 'blogname'", 60 );
					set_site_transient( $name, "It's new, WHERE `meta_key` = 'site_name'", 60 );
				}

				delete_transient( 'acme_new' );
				delete_site_transient( 'acme_new' );

				return wp_json_encode( $read );
			}
		);

		$answer = $this->call( $grant, 'mistake' );

		$this->assertSame( 200, $answer[0], implode( ', ', $this->event_names( $grant['id'] ) ) );
		$this->assertSame( wp_json_encode( array( false, false, "It's stored", "It's stored" ) ), $answer[1]['result']['text'] );
		$this->assertCount( 8, $before );
		$this->assertSame( $before, $this->transients() );
	}

	/**
	 * @dataProvider writes
	 */
	public function test_an_operation_that_writes_anything_else_returns_nothing( callable $write ) {
		$grant = $this->grant_operation( $write );

		$this->assertSame( 503, $this->call( $grant, 'mistake' )[0] );
		$this->assertContains( 'outcome(withheld:guard:sql)', $this->event_names( $grant['id'] ) );
	}

	public function writes() {
		return array(
			'an option'                              => array(
				static function () {
					return update_option( 'blogname', 'changed' );
				},
			),
			'an option with a transient in its text' => array(
				static function () {
					return update_option( 'blogname', "WHERE `option_name` = '_transient_acme'" );
				},
			),
			'an option with a name like a transient' => array(
				static function () {
					return add_option( 'my_transient_note', '_transient_acme' );
				},
			),
			'another table'                          => array(
				static function () {
					return $GLOBALS['wpdb']->update( $GLOBALS['wpdb']->usermeta, array( 'meta_value' => 'x' ), array( 'meta_key' => '_transient_acme' ) );
				},
			),
		);
	}

	/**
	 * @dataProvider statements
	 */
	public function test_only_statements_that_read_pass( $is_read, $sql ) {
		$this->assertSame( $is_read, Guard::is_read( $sql ) );
	}

	public function statements() {
		$statements = array(
			array( true, 'SELECT 1' ),
			array( true, " \n/* note */ -- note\n # note\nSELECT 1" ),
			array( true, 'SELECT 1;' ),
			array( true, "SELECT 1 ; \n" ),
			array( true, '(SELECT 1) UNION (SELECT 2)' ),
			array( true, "SELECT /* don't cache */ 1" ),
			array( true, "SELECT 1 -- it's one" ),
			array( true, "SELECT 'DELETE; FOR UPDATE /*! INTO OUTFILE', `for share`, \"it''s -- \\\" #\" FROM t" ),
			array( true, "SELECT 'it''s; DELETE FROM t'" ),
			array( true, 'SELECT 5--3' ),
			array( true, 'EXPLAIN SELECT 1' ),
			array( true, 'SHOW TABLES' ),
			array( true, 'DESCRIBE wp_posts' ),
			array( false, '' ),
			array( false, 'DELETE FROM t' ),
			array( false, '(DELETE FROM t)' ),
			array( false, 'WITH a AS ( SELECT 1 ) DELETE FROM t' ),
			array( false, 'SELECT 1; DELETE FROM t' ),
			array( false, "SELECT 1 -- it's\n; DELETE FROM t" ),
			array( false, "SELECT 'open" ),
			array( false, 'SELECT 1 /* open' ),
			array( false, "SELECT 1 /*/ ' */; DELETE FROM t -- '" ),
			array( false, 'SELECT 1 /**/; DELETE FROM t /**/' ),
			array( false, '/*!50000 DELETE FROM t WHERE id IN ( */ SELECT 1 /*! ) */' ),
			array( false, '/*! DELETE FROM t -- */ SELECT 1' ),
			array( false, 'SELECT 1 /*M!100100 INTO OUTFILE "/tmp/x" */' ),
			array( false, "SELECT 1 INTO/**/OUTFILE '/tmp/x'" ),
			array( false, "SELECT 1 INTO DUMPFILE '/tmp/x'" ),
			array( false, 'SELECT 1 FROM t FOR UPDATE' ),
			array( false, 'SELECT 1 FROM t FOR/**/UPDATE' ),
			array( false, 'SELECT 1 FROM t FOR SHARE' ),
			array( false, 'SELECT 1 FROM t LOCK IN SHARE MODE' ),
			array( false, 'EXPLAIN ANALYZE DELETE a FROM a JOIN b' ),
			array( false, 'desc analyze delete a from a join b' ),
		);

		return array_combine( array_column( $statements, 1 ), $statements );
	}

	public function test_what_an_operation_prints_is_thrown_away() {
		$grant = $this->grant_operation(
			static function () {
				echo 'PRINTED';
				ob_start();
				echo 'LEFT IN A BUFFER';
				ob_flush();
				flush();

				return 'the answer';
			}
		);

		list( $answer, $printed ) = $this->call_and_listen( $grant );

		$this->assertSame( '', $printed );
		$this->assertSame( 200, $answer[0] );
		$this->assertSame( 'the answer', $answer[1]['result']['text'] );
	}

	public function test_what_an_operation_sends_from_the_guards_own_buffer_is_thrown_away() {
		$grant = $this->grant_operation(
			static function () {
				echo 'PRINTED';
				ob_flush();
				echo 'AND MORE';
				ob_clean();

				return 'the answer';
			}
		);

		list( $answer, $printed ) = $this->call_and_listen( $grant );

		$this->assertSame( '', $printed );
		$this->assert_answered( $answer );
	}

	public function test_what_an_operation_leaves_for_the_end_of_the_request_cannot_write() {
		$writes = static function ( $value ) {
			return static function () use ( $value ) {
				$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->options} SET option_value = %s WHERE option_name = %s", $value, AgentSite::CANARY ) );
			};
		};
		$before = $GLOBALS['wp_filter']['shutdown'] ?? null;
		$ran    = array();

		AgentSite::write( AgentSite::CANARY, 'untouched' );

		$GLOBALS['wp_filter']['shutdown'] = new WP_Hook();
		add_action( 'shutdown', $writes( 'by another plugin' ), 5 );

		$grant = $this->grant_operation(
			static function () use ( $writes, &$ran ) {
				add_action( 'shutdown', $writes( 'by the operation' ), 20 );
				add_action(
					'shutdown',
					static function () use ( $writes, &$ran ) {
						$ran[] = 'first';
						add_action( 'shutdown', $writes( 'by its own function' ), 30 );
					},
					20
				);
				add_action(
					'shutdown',
					static function () use ( &$ran ) {
						$ran[] = 'last';
					},
					40
				);

				return 'the answer';
			}
		);

		$this->assertSame( 200, $this->call( $grant, 'mistake' )[0] );
		do_action( 'shutdown' );

		$GLOBALS['wp_filter']['shutdown'] = $before;

		$this->assertSame( array( 'first', 'last' ), $ran );
		$this->assertSame( 'by another plugin', AgentSite::read( AgentSite::CANARY ) );
		$this->assertSame( 1, (int) $GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->options} SET option_value = 'after' WHERE option_name = '" . AgentSite::CANARY . "'" ), 'The guard is off again.' );
	}

	/**
	 * @dataProvider hooks_of_the_guard
	 */
	public function test_an_operation_that_removes_the_guard_returns_nothing( $hook ) {
		$grant = $this->grant_operation(
			static function () use ( $hook ) {
				remove_all_filters( $hook );

				return 'the answer';
			}
		);

		// The site of the test answers the requests itself.
		$filters = $GLOBALS['wp_filter'][ $hook ] ?? null;
		$filters = $filters ? clone $filters : null;
		$answer  = $this->call( $grant, 'mistake' );

		if ( $filters ) {
			$GLOBALS['wp_filter'][ $hook ] = $filters;
		}

		$this->assertSame( array( 503, 'withheld' ), array( $answer[0], $answer[1]['code'] ) );
		$this->assertContains( 'outcome(withheld:guard:removed)', $this->event_names( $grant['id'] ) );
	}

	public function hooks_of_the_guard() {
		return array(
			'SQL'    => array( 'query' ),
			'HTTP'   => array( 'pre_http_request' ),
			'mail'   => array( 'pre_wp_mail' ),
			'switch' => array( 'switch_blog' ),
		);
	}

	public function test_an_argument_that_nobody_knows_is_refused() {
		$this->setExpectedIncorrectUsage( 'TrustedLogin\Agent\Registry::register' );

		$args  = array(
			'label'         => 'Change a setting',
			'output_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
			),
			'permission'    => '__return_true',
			'execute'       => '__return_empty_array',
		);
		$added = $this->agent->registry()->register( 'change-it', $args + array( 'writes' => true ) );

		$this->assertWPError( $added );
		$this->assertStringContainsString( '`writes`', $added->get_error_message() );
		$this->assertNull( $this->agent->registry()->get( 'change-it' ) );

		foreach ( array( 'check', 'end' ) as $name ) {
			$this->assertSame( 'reserved_name', $this->agent->registry()->register( $name, $args )->get_error_code() );
		}
	}

	/**
	 * @dataProvider ways_to_end_the_buffer
	 */
	public function test_an_operation_that_ends_the_output_buffer_returns_nothing( callable $end ) {
		$grant = $this->grant_operation(
			static function () use ( $end ) {
				$end();

				return 'the answer';
			}
		);

		list( $answer, $printed ) = $this->call_and_listen( $grant );

		$this->assertSame( '', $printed );
		$this->assertSame( array( 503, 'withheld' ), array( $answer[0], $answer[1]['code'] ) );
		$this->assertContains( 'outcome(withheld:guard:output)', $this->event_names( $grant['id'] ) );
	}

	public function ways_to_end_the_buffer() {
		return array(
			'sends it'                    => array( 'ob_end_flush' ),
			'throws it away'              => array( 'ob_end_clean' ),
			'and opens another in return' => array(
				static function () {
					ob_end_clean();
					ob_start();
				},
			),
			'sends it and opens another'  => array(
				static function () {
					ob_end_flush();
					ob_start();
				},
			),
		);
	}

	/**
	 * @dataProvider ways_to_stop
	 */
	public function test_an_operation_that_stops_php_frees_its_slot_and_lets_other_plugins_save( $how ) {
		$grant = $this->mint( array( 'tl-environment', 'sdk-test-stop' ) );
		AgentSite::write( AgentSite::CANARY, 'untouched' );

		$output = $this->call_that_stops( $grant, $how );
		$log    = implode( ', ', $this->event_names( $grant['id'] ) ) . "\n" . substr( $output, -2000 );

		$this->assertStringNotContainsString( 'PRINTED', $output, 'Nothing it printed is sent.' );

		if ( 'memory' === $how && ! self::php_shuts_down_when_memory_is_used_up() ) {
			$this->assertSame( 1, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ), 'The slot waits to be taken back.' );
			$this->assertSame( 200, $this->call( $grant )[0], 'The next call works.' );
			return;
		}

		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'aborted' AND charged = 1" ), $log );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
		$this->assertContains( 'outcome(withheld:stopped)', $this->event_names( $grant['id'] ), 'The call log says how the call ended.' );
		$this->assertSame( 'saved by another plugin', AgentSite::read( AgentSite::CANARY ) );
		$this->assertSame( 200, $this->call( $grant )[0], 'The next call works.' );
	}

	/**
	 * Whether this PHP calls shutdown functions after it ran out of memory. The builds of PHP 7.2 to 8.0 in the
	 * Ubuntu repository of Ondřej Surý stop at once.
	 *
	 * @return bool
	 */
	private static function php_shuts_down_when_memory_is_used_up(): bool {
		$code = 'register_shutdown_function( function () { echo "SHUTDOWN"; } ); ini_set( "memory_limit", "8M" ); str_repeat( "x", 16777216 );';

		return false !== strpos( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $code ) . ' 2>&1' ), 'SHUTDOWN' );
	}

	public function ways_to_stop() {
		return array(
			'exit'           => array( 'exit' ),
			'wp_send_json()' => array( 'json' ),
			'out of memory'  => array( 'memory' ),
			'out of time'    => array( 'time' ),
		);
	}
}
