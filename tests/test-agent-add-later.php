<?php
/**
 * Allowing agent access while support access is active.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The button "Allow AI agent access" of the agent box.
 *
 * @group agent
 */
class TrustedLoginAgentAddLaterTest extends AgentTestCase {

	/**
	 * The Grant Support Access page.
	 *
	 * @return string HTML.
	 */
	private function page() {
		return AgentSite::property( AgentSite::property( $this->client, 'admin' ), 'form' )->get_auth_screen();
	}

	/**
	 * Presses "Allow AI agent access".
	 *
	 * @param string[] $operations Ticked actions.
	 *
	 * @return array|WP_Error
	 */
	private function allow_agent( array $operations = array( 'tl-environment' ) ) {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->fill_grant_form( $operations );
		$_POST['tl_agent_only'] = '1';

		$result = $this->client->grant_access();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		$_POST    = array();
		$_REQUEST = array();

		return $result;
	}

	/**
	 * When support access ends.
	 *
	 * @return int
	 */
	private function support_expiration() {
		return (int) $this->support()->get_expiration( $this->support()->get_first() );
	}

	/**
	 * @dataProvider reasons_to_add_it_later
	 */
	public function test_the_box_is_on_the_page_while_no_agent_access_is_open( $before ) {
		call_user_func( $before->bindTo( $this, self::class ) );

		$html = $this->page();

		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $html );
		$this->assertStringContainsString( 'Allow AI agent access', $html );

		$this->assertIsArray( $this->allow_agent() );
		$this->assertSame( 'active', $this->agent->grants()->all()[0]['status'] );

		$html = $this->page();

		$this->assertStringNotContainsString( 'name="tl_agent[enabled]"', $html, 'One agent access at a time.' );
		$this->assertStringContainsString( 'name="tl_agent_end"', $html );
	}

	public function reasons_to_add_it_later() {
		return array(
			'the box was not ticked'    => array(
				function () {
					$this->grant_support_access();
				},
			),
			'the customer ended it'     => array(
				function () {
					$this->post_agent_form( 'end', $this->grant_with_agent()['id'] );
				},
			),
			'72 hours have passed'      => array(
				function () {
					$this->change_grant( $this->grant_with_agent()['id'], array( 'expires_at' => time() - 1 ) );
				},
			),
			'the vendor had no key'     => array(
				function () {
					AgentSite::write( AgentSite::KEY_LIST, null );
					$this->grant_support_access( array( 'tl-environment' ) );
					$this->publish_keys( $this->key );
				},
			),
			'no action was ticked'      => array(
				function () {
					$this->grant_support_access( array() );
				},
			),
		);
	}

	public function test_a_paused_agent_access_is_resumed_and_not_added_again() {
		$this->post_agent_form( 'pause', $this->grant_with_agent()['id'] );

		$this->assertStringNotContainsString( 'name="tl_agent[enabled]"', $this->page() );
	}

	public function test_the_grant_form_has_no_second_button() {
		$html = $this->page();

		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $html );
		$this->assertStringNotContainsString( 'Allow AI agent access', $html );
	}

	public function test_allowing_the_agent_leaves_support_access_as_it_is() {
		$this->grant_support_access();
		update_user_option( $this->support()->get_first()->ID, 'tl_acme-support_expires', time() + 2 * DAY_IN_SECONDS );

		$before = $this->support_expiration();
		$told   = did_action( 'trustedlogin/acme-support/access/extended' );

		$this->assertIsArray( $this->allow_agent() );

		$grant = $this->agent->grants()->all()[0];

		$this->assertSame( $before, $this->support_expiration() );
		$this->assertSame( $before, (int) $grant['expires_at'], 'It ends with support access.' );
		$this->assertSame( $this->support_id(), $grant['support_id'] );
		$this->assertSame( $before, (int) end( AgentSite::$envelopes )['expiresAt'] );
		$this->assertArrayHasKey( 'tl_agent', end( AgentSite::$envelopes )['metaData'] );
		$this->assertSame( $told, did_action( 'trustedlogin/acme-support/access/extended' ) );
	}

	public function test_allowing_the_agent_never_gives_support_access() {
		$this->assertWPError( $this->allow_agent() );
		$this->assertNull( $this->support()->get_first() );

		$this->grant_support_access();
		update_user_option( $this->support()->get_first()->ID, 'tl_acme-support_expires', time() - 60 );

		$this->assertWPError( $this->allow_agent() );
		$this->assertLessThan( time(), $this->support_expiration() );
		$this->assertSame( array(), $this->agent->grants()->all() );
	}

	public function test_support_access_stays_when_the_service_does_not_take_the_agent() {
		$this->grant_support_access();
		AgentSite::$refuse_envelopes = 500;

		$this->assertWPError( $this->allow_agent() );
		$this->assertNotNull( $this->support()->get_first() );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS, $this->support_expiration() );

		$this->agent->send_end_emails();

		$this->assertSame( 'delivery failed', $this->agent->grants()->all()[0]['end_reason'] );
		$this->assertSame( array(), $this->mails );
	}

	public function test_the_fields_are_sent_by_a_script_of_their_own() {
		$this->page();

		$script = wp_scripts()->registered['trustedlogin-agent-acme-support'];

		$this->assertTrue( wp_script_is( 'trustedlogin-agent-acme-support', 'enqueued' ) );
		$this->assertStringContainsString( 'tl_agent', implode( '', $script->extra['after'] ) );
		$this->assertStringNotContainsString( 'tl_agent', file_get_contents( dirname( __DIR__ ) . '/src/assets/trustedlogin.js' ), 'An older plugin of the vendor can load its own trustedlogin.js.' );
	}
}
