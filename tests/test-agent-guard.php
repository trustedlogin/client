<?php
/**
 * What operation code can't do to the site, to the call or to the answer.
 *
 * @package TrustedLogin\Client
 */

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
	 * @dataProvider ways_to_stop
	 */
	public function test_an_operation_that_stops_php_frees_its_slot_and_lets_other_plugins_save( $how ) {
		$grant = $this->mint( array( 'tl-environment', 'sdk-test-stop' ) );
		AgentSite::write( AgentSite::CANARY, 'untouched' );

		$this->call_that_stops( $grant, $how );

		$this->assertSame( 1, $this->count_rows( 'admissions', $grant['id'], "state = 'aborted' AND charged = 1" ) );
		$this->assertSame( 0, $this->count_rows( 'slots', $grant['id'], "holder <> ''" ) );
		$this->assertContains( 'outcome(withheld:stopped)', $this->event_names( $grant['id'] ), 'The call log says how the call ended.' );
		$this->assertSame( 'saved by another plugin', AgentSite::read( AgentSite::CANARY ) );
		$this->assertSame( 200, $this->call( $grant )[0], 'The next call works.' );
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
