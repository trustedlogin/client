<?php
/**
 * Sites without agent access load none of its code.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Agent;
use TrustedLogin\Client;
use TrustedLogin\Tests\Helpers\AgentProcess;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Starts the vendor's plugin in a process that has loaded nothing yet. Sites with a PHP
 * older than 7.2 are in tests/compat, because agent code does not even parse there.
 *
 * @group agent
 */
class TrustedLoginAgentLoadingTest extends AgentTestCase {

	/**
	 * Starts the vendor's plugin on a site.
	 *
	 * @param array       $agent         The vendor's `agent` settings.
	 * @param string|null $wp_version    WordPress version of the site. Default: the one the tests run on.
	 * @param string|null $shown_version What a plugin puts in $wp_version.
	 *
	 * @return array{files: string[], rest: array, page: string} See tests/Helpers/agent-process.php.
	 */
	private function load( array $agent, $wp_version = null, $shown_version = null ) {
		$process = new AgentProcess( 'load' );
		$process->give( compact( 'agent', 'wp_version', 'shown_version' ) );

		return $process->answer();
	}

	public function test_agent_code_loads_from_wordpress_5_7_when_the_vendor_turned_it_on() {
		$this->assertContains( 'Agent.php', $this->load( array( 'enabled' => true ), '5.7' )['files'] );
	}

	public function test_no_agent_code_loads_below_wordpress_5_7() {
		$this->assertSame( array(), $this->load( array( 'enabled' => true ), '5.6.14' )['files'] );
	}

	public function test_a_plugin_that_hides_the_version_does_not_turn_agent_access_off() {
		$this->assertContains( 'Agent.php', $this->load( array( 'enabled' => true ), null, '0.0' )['files'] );
	}

	/**
	 * @dataProvider settings_that_are_off
	 */
	public function test_no_agent_code_loads_when_the_vendor_did_not_turn_it_on( $enabled ) {
		$this->assertSame( array(), $this->load( array( 'enabled' => $enabled ) )['files'] );
	}

	public function settings_that_are_off() {
		return array(
			'false'         => array( false ),
			'missing'       => array( null ),
			'not a boolean' => array( '1' ),
		);
	}

	public function test_agent_access_adds_only_its_own_address_for_visitors() {
		$on    = $this->load( array( 'enabled' => true ) );
		$off   = $this->load( array( 'enabled' => false ) );
		$agent = 'POST ' . AgentSite::ROUTE;

		$this->assertSame( 400, $on['rest'][ $agent ][0], 'It refuses an unsigned request.' );
		$this->assertSame( 404, $off['rest'][ $agent ][0] );

		$index = &$on['rest']['GET /'][1];

		$this->assertContains( 'trustedlogin/v1', $index['namespaces'] );
		$this->assertArrayHasKey( AgentSite::ROUTE, $index['routes'] );

		$index['namespaces'] = array_values( array_diff( $index['namespaces'], array( 'trustedlogin/v1' ) ) );
		unset( $on['rest'][ $agent ], $off['rest'][ $agent ], $index['routes']['/trustedlogin/v1'], $index['routes'][ AgentSite::ROUTE ] );

		$this->assertSame( 200, $off['rest']['GET /wp/v2/posts'][0] );
		$this->assertSame( 401, $off['rest']['POST /wp/v2/posts'][0] );
		$this->assertSame( 401, $off['rest']['GET /wp/v2/users/me'][0] );
		$this->assertSame( $off['rest'], $on['rest'], 'Every other answer is the same.' );
		$this->assertSame( $off['page'], $on['page'], 'Public pages are the same.' );
		$this->assertStringContainsString( '<title>', $off['page'] );
	}

	public function test_agent_data_can_be_removed_after_the_vendor_turned_it_off() {
		$client = new Client( AgentSite::config( array( 'enabled' => false ) ), false );

		$this->assertTrue( $this->agent->storage()->ready() );
		$this->assertInstanceOf( Agent::class, $client->agent() );
		$this->assertSame( 4, $client->agent()->uninstall()['tables'] );
		$this->assertFalse( $this->agent->storage()->installed() );
	}
}
