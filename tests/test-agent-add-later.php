<?php
/**
 * Allowing agent access while support access is active.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentCopy;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';
require_once __DIR__ . '/Helpers/AgentCopy.php';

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

		$this->assertTrue( $this->allow_agent()['success'] );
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

		$this->assertTrue( $this->allow_agent()['success'] );

		$grant = $this->agent->grants()->all()[0];

		$this->assertSame( $before, $this->support_expiration() );
		$this->assertSame( $before, (int) $grant['expires_at'], 'It ends with support access.' );
		$this->assertSame( $this->support_id(), $grant['support_id'] );
		$this->assertSame( $before, (int) end( AgentSite::$envelopes )['expiresAt'] );
		$this->assertArrayHasKey( 'tl_agent', end( AgentSite::$envelopes )['metaData'] );
		$this->assertSame( $told, did_action( 'trustedlogin/acme-support/access/extended' ) );
	}

	public function test_allowing_the_agent_never_gives_support_access() {
		$this->assertFalse( $this->allow_agent()['success'] );
		$this->assertNull( $this->support()->get_first() );

		$this->grant_support_access();
		update_user_option( $this->support()->get_first()->ID, 'tl_acme-support_expires', time() - 60 );

		$this->assertFalse( $this->allow_agent()['success'] );
		$this->assertLessThan( time(), $this->support_expiration() );
		$this->assertSame( array(), $this->agent->grants()->all() );
	}

	/**
	 * @dataProvider people_who_may_not_allow_the_agent
	 */
	public function test_a_request_that_may_not_allow_the_agent_changes_nothing( $before ) {
		$this->grant_support_access();
		update_user_option( $this->support()->get_first()->ID, 'tl_acme-support_expires', time() + DAY_IN_SECONDS );

		$expiration = $this->support_expiration();
		$sent       = count( AgentSite::$envelopes );

		call_user_func( $before->bindTo( $this, self::class ) );

		$this->assertFalse( $this->allow_agent()['success'] );
		$this->assertSame( $expiration, $this->support_expiration() );
		$this->assertCount( $sent, AgentSite::$envelopes );
		$this->assertSame( array(), $this->agent->grants()->all() );
	}

	public function people_who_may_not_allow_the_agent() {
		return array(
			'without the capability for agents' => array(
				function () {
					add_filter(
						'trustedlogin/acme-support/agent/grant_capability',
						static function () {
							return 'do_not_allow';
						}
					);
				},
			),
			'who may not create users'          => array(
				function () {
					add_filter(
						'map_meta_cap',
						static function ( $caps, $cap ) {
							return 'create_users' === $cap ? array( 'do_not_allow' ) : $caps;
						},
						10,
						2
					);
				},
			),
			'from another page'                 => array(
				function () {
					add_action(
						'wp_ajax_tl_acme-support_allow_agent',
						static function () {
							$_POST['_nonce']    = 'wrong';
							$_REQUEST['_nonce'] = 'wrong';
						},
						0
					);
				},
			),
		);
	}

	public function test_the_customer_reads_an_error_of_the_service_as_text() {
		$this->grant_support_access();
		AgentSite::$refuse_envelopes = 503;

		$this->assertSame( "The support team's site is temporarily unreachable. Please try again in a few minutes.", $this->allow_agent()['data']['message'] );
	}

	/**
	 * Starts another plugin of the vendor, with an SDK from before agent access. It answers the Grant action when it loads first.
	 *
	 * @return object Its Client.
	 */
	private function start_earlier_plugin() {
		if ( ! class_exists( 'EarlierCopy\TrustedLogin\Client' ) ) {
			AgentCopy::load(
				'EarlierCopy',
				array(
					"const VERSION = '" . TrustedLogin\Client::VERSION . "'" => "const VERSION = '1.12.0'",
					"get_setting( 'agent/enabled', false )" => "get_setting( 'none', false )",
				)
			);
		}

		remove_all_actions( 'wp_ajax_tl_acme-support_gen_support' );
		remove_all_actions( 'wp_ajax_tl_acme-support_allow_agent' );

		$earlier      = new EarlierCopy\TrustedLogin\Client( new EarlierCopy\TrustedLogin\Config( AgentSite::settings() ) );
		$this->client = AgentSite::start();
		$this->agent  = AgentSite::agent();

		return $earlier;
	}

	public function test_an_older_plugin_that_loads_first_does_not_extend_support_access() {
		$this->start_earlier_plugin();
		$this->test_allowing_the_agent_leaves_support_access_as_it_is();
		$this->assertCount( 1, $this->agent->grants()->all() );
	}

	public function test_support_access_stays_when_the_service_does_not_take_the_agent() {
		$this->grant_support_access();
		AgentSite::$refuse_envelopes = 500;

		$this->assertFalse( $this->allow_agent()['success'] );
		$this->assertNotNull( $this->support()->get_first() );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS, $this->support_expiration() );

		$this->agent->send_end_emails();

		$this->assertSame( 'delivery failed', $this->agent->grants()->all()[0]['end_reason'] );
		$this->assertSame( array(), $this->mails );
	}

	public function test_agent_access_the_vendor_has_stays_when_the_service_does_not_take_the_next_one() {
		$first = $this->grant_with_agent();
		$sent  = AgentSite::read_list( AgentSite::ENVELOPES );

		// A second administrator still has the page with the box open.
		AgentSite::$refuse_envelopes = 500;

		$this->assertFalse( $this->allow_agent( array( 'tl-environment', 'tl-plugins' ) )['success'] );
		$this->assertSame( $sent, AgentSite::read_list( AgentSite::ENVELOPES ), 'The vendor still gets the first one.' );

		$reasons = wp_list_pluck( $this->agent->grants()->all(), 'end_reason', 'id' );

		$this->assertCount( 2, $reasons );
		$this->assertSame( '', $reasons[ $first['id'] ] );
		$this->assertContains( 'delivery failed', $reasons );
		$this->assert_answered( $this->call( array_merge( $first, array( 'run_ref' => 'run-1' ) ) ) );

		AgentSite::$refuse_envelopes = 0;

		$this->assertTrue( $this->allow_agent()['success'] );
		$this->assertSame( 'replaced', $this->grant_row( $first['id'] )['end_reason'] );
		$this->assertSame( 1, $this->agent->grants()->count_open() );
	}

	/**
	 * @dataProvider ways_to_send_agent_access
	 */
	public function test_agent_access_that_the_service_could_not_store_ends_and_the_customer_is_told( $send, $emails ) {
		$send = $send->bindTo( $this, self::class );
		$send();

		$this->assertStringContainsString( 'TrustedLogin could not store the AI agent access', $this->page() );
		$this->assertSame( array( 'delivery failed' ), array_values( array_unique( wp_list_pluck( $this->agent->grants()->all(), 'end_reason' ) ) ) );
		$this->assertNotNull( $this->support()->get_first(), 'Support access works.' );
		$this->assertCount( $emails, $this->mails );
	}

	/**
	 * @dataProvider grants_by_the_earlier_plugin
	 */
	public function test_agent_access_that_the_service_could_not_store_ends_when_an_earlier_plugin_sent_it( $has_support ) {
		$earlier = $this->start_earlier_plugin();

		if ( $has_support ) {
			$this->grant_with_agent();
		}

		// The earlier plugin answers the Grant button. The page is of the plugin with agent access.
		$newer                     = $this->client;
		$this->client              = $earlier;
		AgentSite::$keeps_metadata = array();

		$this->assertIsArray( $this->grant_support_access( array( 'tl-environment' ) ) );
		$this->client = $newer;

		$this->assertArrayHasKey( 'tl_agent', end( AgentSite::$envelopes )['metaData'] );
		$this->assertSame( 0, $this->agent->grants()->count_open() );
		$this->assertStringContainsString( 'TrustedLogin could not store the AI agent access', $this->page() );
		$this->assertNotNull( $this->support()->get_first(), 'Support access works.' );
	}

	public function grants_by_the_earlier_plugin() {
		return array(
			'a new grant'  => array( false ),
			'an extension' => array( true ),
		);
	}

	public function ways_to_send_agent_access() {
		$lose = static function () {
			AgentSite::$keeps_metadata = array();
		};

		return array(
			'with a new grant of support access' => array(
				function () use ( $lose ) {
					$lose();
					$this->assertIsArray( $this->grant_support_access( array( 'tl-environment' ) ) );
				},
				0,
			),
			'with the button'                    => array(
				function () use ( $lose ) {
					$this->grant_support_access();
					$lose();
					$this->assertTrue( $this->allow_agent()['success'] );
				},
				0,
			),
			'again, with an extension'           => array(
				function () use ( $lose ) {
					$this->grant_with_agent();
					$lose();
					$this->assertIsArray( $this->grant_support_access() );
				},
				1,
			),
			'in place of an earlier one'         => array(
				function () use ( $lose ) {
					$this->grant_with_agent();
					$lose();
					$this->assertTrue( $this->allow_agent()['success'] );
				},
				1,
			),
		);
	}

	public function test_agent_access_stays_when_the_service_kept_it_or_says_nothing() {
		foreach ( array( array( 'tl_agent' ), null ) as $kept ) {
			AgentSite::$keeps_metadata = $kept;
			$this->grant_with_agent();

			$this->assertStringNotContainsString( 'could not store', $this->page() );
			$this->assertSame( 1, $this->agent->grants()->count_open() );
		}

		// Without agent access, nothing is lost.
		$this->post_agent_form( 'end', $this->agent->grants()->all()[0]['id'] );
		$this->page();
		AgentSite::$keeps_metadata = array();
		$this->grant_support_access();

		$this->assertStringNotContainsString( 'could not store', $this->page() );
	}

	public function test_the_fields_are_sent_by_a_script_of_their_own() {
		$this->page();

		$script = wp_scripts()->registered['trustedlogin-agent-acme-support'];

		$this->assertTrue( wp_script_is( 'trustedlogin-agent-acme-support', 'enqueued' ) );
		$this->assertStringContainsString( 'tl_agent', implode( '', $script->extra['after'] ) );
		$this->assertStringContainsString( "'_allow_agent'", implode( '', $script->extra['after'] ) );
		$this->assertStringNotContainsString( 'tl_agent', file_get_contents( dirname( __DIR__ ) . '/src/assets/trustedlogin.js' ), 'An older plugin of the vendor can load its own trustedlogin.js.' );
	}
}
