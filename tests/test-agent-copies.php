<?php
/**
 * Several copies of the SDK, and several Form objects, for one vendor.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Form;
use TrustedLogin\Logging;
use TrustedLogin\SiteAccess;
use TrustedLogin\Tests\Helpers\AgentCopy;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';
require_once __DIR__ . '/Helpers/AgentCopy.php';

/**
 * Two plugins of a vendor can each bring a copy of the SDK with the same namespace.
 * The newest copy with agent access on does everything for agents.
 *
 * @group agent
 */
class TrustedLoginAgentCopiesTest extends AgentTestCase {

	/**
	 * Makes a newer copy, which adds a field to a built-in action, and an older one.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		if ( ! class_exists( 'NewerCopy\TrustedLogin\Client' ) ) {
			AgentCopy::load(
				'NewerCopy',
				array(
					"const VERSION = '" . TrustedLogin\Client::VERSION . "'" => "const VERSION = '99.0.0'",
					"'You do not have permission to grant agent access.'" => "'The newer copy says no.'",
					"'updates_checked_at' => array(" => "'new_field' => array( 'type' => 'string' ), 'updates_checked_at' => array(",
				)
			);
			AgentCopy::load( 'OlderCopy', array( "const VERSION = '" . TrustedLogin\Client::VERSION . "'" => "const VERSION = '1.0.0'" ) );
		}
	}

	/**
	 * Starts the vendor's other plugin.
	 *
	 * @param string $copy  NewerCopy or OlderCopy.
	 * @param array  $agent Changes to its `agent` settings.
	 *
	 * @return object Its Client.
	 */
	private function start_other_plugin( $copy, array $agent = array() ) {
		$client = "{$copy}\\TrustedLogin\\Client";
		$config = "{$copy}\\TrustedLogin\\Config";
		$client = new $client( new $config( AgentSite::settings( $agent ) ) );

		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();

		return $client;
	}

	/**
	 * The Grant Support Access page that a plugin prints.
	 *
	 * @param object $client Client of that plugin.
	 *
	 * @return string HTML.
	 */
	private function page( $client ) {
		return AgentSite::property( AgentSite::property( $client, 'admin' ), 'form' )->get_auth_screen();
	}

	/**
	 * All agent grants.
	 *
	 * @return array[]
	 */
	private function grants() {
		return $this->agent->grants()->all();
	}

	public function test_a_form_the_vendor_builds_shows_the_agent_parts() {
		$this->mint();

		$config  = AgentSite::config();
		$logging = new Logging( $config );
		$form    = new Form( $config, $logging, $this->support(), new SiteAccess( $config, $logging ) );
		$html    = $form->get_auth_screen();

		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $html );
		$this->assertStringContainsString( 'name="tl_agent_end"', $html );
		$this->assertSame( $html, $form->get_auth_screen(), 'The same form can be printed again.' );
	}

	public function test_a_form_of_another_vendor_has_no_agent_parts() {
		$settings                        = AgentSite::settings();
		$settings['vendor']['namespace'] = 'other-vendor';
		$config                          = new TrustedLogin\Config( $settings );
		$logging                         = new Logging( $config );
		$form                            = new Form( $config, $logging, new TrustedLogin\SupportUser( $config, $logging ), new SiteAccess( $config, $logging ) );

		$this->assertStringNotContainsString( 'tl-agent', $form->get_auth_screen() );
	}

	/**
	 * @dataProvider other_copies
	 */
	public function test_two_plugins_print_one_form_with_one_box( $copy ) {
		$other = $this->start_other_plugin( $copy );
		$html  = $this->page( $this->client ) . $this->page( $other );

		$this->assertSame( 1, substr_count( $html, 'name="tl_agent[enabled]"' ) );
		$this->assertSame( 1, substr_count( $html, 'data-access="grant"' ) );
	}

	/**
	 * @dataProvider other_copies
	 */
	public function test_the_agent_can_read_what_both_plugins_describe( $copy ) {
		$can_read = static function ( $name ) {
			return array( 'can_read' => array( $name => array( 'options' => array( 'acme_note' => $name ) ) ) );
		};

		// Both plugins load before WordPress starts its REST API.
		unset( $GLOBALS['trustedlogin_agent_copies'] );
		$this->client = new TrustedLogin\Client( AgentSite::config( $can_read( 'one' ) ) );
		$other        = $this->start_other_plugin( $copy, $can_read( 'two' ) );
		$agent        = 'NewerCopy' === $copy ? $other->agent() : $this->client->agent();

		$this->assertTrue( $agent->is_owner() );
		$this->assertStringContainsString( 'one', $agent->registry()->get( 'one' )['description'] );
		$this->assertStringContainsString( 'two', $agent->registry()->get( 'two' )['description'] );
	}

	/**
	 * @dataProvider other_copies
	 */
	public function test_one_tick_makes_one_grant( $copy ) {
		$this->start_other_plugin( $copy );

		$asked = (int) AgentSite::read( AgentSite::KEY_LIST_SERVED );
		$this->grant_with_agent();

		$this->assertCount( 1, $this->grants() );
		$this->assertSame( $asked + 1, (int) AgentSite::read( AgentSite::KEY_LIST_SERVED ), 'The vendor is asked for its keys once.' );
	}

	public function other_copies() {
		return array(
			'a newer copy' => array( 'NewerCopy' ),
			'an older one' => array( 'OlderCopy' ),
		);
	}

	public function test_the_copy_that_made_the_grant_answers_the_calls() {
		$this->start_other_plugin( 'NewerCopy' );

		$grant  = $this->grant_with_agent( array( 'tl-plugins' ) );
		$answer = $this->call( array_merge( $grant, array( 'run_ref' => 'run-1' ) ), 'tl-plugins' );

		$this->assertNotSame( $this->agent->registry()->get( 'tl-plugins' )['hash'], json_decode( $grant['operations'], true )['tl-plugins'], 'The newest copy made the grant.' );
		$this->assertSame( 200, $answer[0], $answer[2] );
	}

	public function test_the_newest_copy_answers_the_button_that_allows_the_agent() {
		$this->start_other_plugin( 'NewerCopy' );
		$this->grant_support_access();

		$this->assertTrue( $this->allow_agent()['success'] );
		$this->assertCount( 1, $this->grants() );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( 'The newer copy says no.', $this->allow_agent()['data']['message'] );
	}

	public function test_the_page_has_the_styles_of_the_copy_that_prints_it() {
		wp_deregister_style( 'trustedlogin-acme-support' );
		$this->page( $this->client );
		$this->assertFalse( wp_style_is( 'trustedlogin-agent-acme-support', 'enqueued' ), 'No other copy loaded its styles.' );

		// WordPress keeps the first stylesheet of a name.
		wp_register_style( 'trustedlogin-acme-support', 'https://tl-customer.test/older/trustedlogin.css' );
		$this->page( $this->client );

		$this->assertTrue( wp_style_is( 'trustedlogin-agent-acme-support', 'enqueued' ) );
		$this->assertSame( $this->agent->config()->get_setting( 'paths/css' ), wp_styles()->registered['trustedlogin-agent-acme-support']->src );

		wp_deregister_style( 'trustedlogin-acme-support' );
		wp_deregister_style( 'trustedlogin-agent-acme-support' );
	}

	public function test_a_callback_that_names_the_class_of_another_copy_breaks_no_other_page() {
		$messages = array();
		add_filter( 'trustedlogin/acme-support/logging/enabled', '__return_true' );
		add_action(
			'trustedlogin/acme-support/logging/log',
			static function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);
		add_action(
			'trustedlogin/acme-support/agent/register_operations',
			static function ( OlderCopy\TrustedLogin\Agent\Registrar $registrar ) {} // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found
		);

		$running      = $GLOBALS['wp_current_filter'];
		$this->client = AgentSite::start();

		$this->assertSame( $running, $GLOBALS['wp_current_filter'], 'WordPress knows which hooks are running.' );
		$this->assertSame( 200, rest_do_request( new WP_REST_Request( 'GET', '/' ) )->get_status() );
		$this->assertStringContainsString( 'data-access="grant"', $this->page( $this->client ) );
		$this->assertStringContainsString( 'OlderCopy', implode( "\n", $messages ) );
	}

	public function test_a_newer_copy_without_agents_leaves_them_to_the_other() {
		$other = $this->start_other_plugin( 'NewerCopy', array( 'enabled' => false ) );

		$this->grant_with_agent();

		$this->assertCount( 1, $this->grants() );
		$this->assertStringContainsString( 'name="tl_agent_end"', $this->page( $other ), 'Its page shows them too.' );
	}

	public function test_a_refused_envelope_ends_the_grant_of_the_other_copy() {
		$this->start_other_plugin( 'NewerCopy' );
		AgentSite::$refuse_envelopes = 500;

		$this->assertWPError( $this->grant_support_access( array( 'tl-environment' ) ) );

		$this->assertSame( array( 'delivery failed' ), wp_list_pluck( $this->grants(), 'end_reason' ) );
	}
}
