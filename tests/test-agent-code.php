<?php
/**
 * The agent code, which the customer sends to support so that a bot can start.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The access key can be worked out from the address of the site, and customers post it in public.
 * The code is random, and only the customer and the vendor have it.
 *
 * @group agent
 */
class TrustedLoginAgentCodeTest extends AgentTestCase {

	/**
	 * The code the vendor finds in the last envelope.
	 *
	 * @return string|null Null when the handle holds none.
	 */
	private function sent_code() {
		return self::code_in( Codec::b64url_decode( end( AgentSite::$envelopes )['metaData']['tl_agent'] ) );
	}

	/**
	 * The code in a sealed handle.
	 *
	 * @param string $sealed Raw sealed box.
	 *
	 * @return string|null
	 */
	private static function code_in( $sealed ) {
		$handle = json_decode( (string) sodium_crypto_box_seal_open( $sealed, AgentSite::box() ), true );

		return isset( $handle['agent_code'] ) ? $handle['agent_code'] : null;
	}

	/**
	 * The code on the Grant Support Access page.
	 *
	 * @return string Empty when the page shows none.
	 */
	private function shown_code() {
		$html = AgentSite::property( AgentSite::property( $this->client, 'admin' ), 'form' )->get_auth_screen();

		$this->assertStringNotContainsString( 'slot', $html );

		return preg_match( '/<input[^>]*class="[^"]*tl-agent-code__field[^"]*"[^>]*value="([^"]*)"/', $html, $match ) ? $match[1] : '';
	}

	public function test_the_vendor_gets_the_code_that_the_customer_sees() {
		$grant = $this->grant_with_agent();
		$sent  = $this->sent_code();

		// 10 of 32 characters. I, O, 0 and 1 are left out.
		$this->assertMatchesRegularExpression( '/^[A-HJ-NP-Z2-9]{10}$/', $sent );
		$this->assertSame( substr( $sent, 0, 5 ) . '-' . substr( $sent, 5 ), $this->shown_code() );

		$this->grant_support_access();
		$this->assertSame( $sent, $this->sent_code(), 'Extending support access keeps the code.' );

		$this->grant_with_agent();
		$this->assertNotSame( $sent, $this->sent_code(), 'New agent access has a new code.' );

		$this->assertSame( '', $this->grant_row( $grant['id'] )['agent_code'], 'The code of ended access is gone.' );
	}

	public function test_nobody_but_the_vendor_can_read_the_code() {
		$grant = $this->grant_with_agent();
		$code  = $this->sent_code();
		$texts = array(
			'the service'     => wp_json_encode( AgentSite::$requests ) . wp_json_encode( AgentSite::$envelopes ),
			'the call log'    => wp_json_encode( $this->events( $grant['id'] ) ),
			'an agent\'s call' => $this->call( array_merge( $grant, array( 'run_ref' => 'run-1' ) ) )[2],
		);

		$this->client->revoke_access( 'all' );
		$this->agent->cron();
		$texts['the end email'] = wp_json_encode( $this->mails );

		foreach ( $texts as $where => $text ) {
			$this->assertNotSame( '[]', $text, $where );
			$this->assertStringNotContainsString( substr( $code, 0, 5 ), $text, $where );
			$this->assertStringNotContainsString( substr( $code, 5 ), $text, $where );
		}
	}

	public function test_the_code_is_shown_while_access_is_open() {
		$this->assertSame( '', $this->shown_code() );

		$this->grant_support_access();
		$this->assertSame( '', $this->shown_code(), 'Support access alone has none.' );

		$grant = $this->grant_with_agent();
		$this->post_agent_form( 'pause', $grant['id'] );
		$this->assertNotSame( '', $this->shown_code(), 'The customer can resume it.' );

		$this->post_agent_form( 'end', $grant['id'] );
		$this->assertSame( '', $this->shown_code() );
	}

	/**
	 * @dataProvider actors
	 */
	public function test_the_code_is_shown_only_when_a_bot_may_use_the_access( $actors, $is_shown ) {
		$this->client = AgentSite::start( array( 'actors' => $actors ) );
		$this->agent  = AgentSite::agent();
		$this->grant_with_agent();

		$this->assertSame( $is_shown, '' !== $this->shown_code() );
	}

	public function actors() {
		return array(
			'staff'  => array( 'staff', false ),
			'bot'    => array( 'bot', true ),
			'anyone' => array( 'any', true ),
		);
	}

	public function test_a_support_login_does_not_see_the_code() {
		$this->grant_with_agent();

		$support = $this->support()->get_first();
		$support->set_role( 'administrator' );
		$support->add_cap( 'create_users' );
		is_multisite() && grant_super_admin( $support->ID );
		wp_set_current_user( $support->ID );

		$this->assertTrue( current_user_can( 'create_users' ) );
		$this->assertSame( '', $this->shown_code() );
	}

	public function test_a_request_link_has_no_code() {
		$delivery = $this->collect_deliveries();
		$grant    = $this->grant_from_link();

		$this->assertSame( '', $this->grant_row( $grant['id'] )['agent_code'] );
		$this->assertNull( self::code_in( $delivery->sent[0]['sealed'] ), 'The vendor asked for it, so it knows the run.' );
	}

	public function test_access_ends_on_tables_from_before_the_code() {
		global $wpdb;

		$grant   = $this->grant_with_agent();
		$storage = $this->agent->storage();

		$wpdb->query( "ALTER TABLE {$storage->table( 'grants' )} DROP agent_code" );
		update_option( $storage->option( 'agent_schema' ), '6' );

		$this->client->revoke_access( 'all' );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );

		$this->grant_with_agent();
		$this->assertNotSame( '', $this->shown_code() );
	}
}
