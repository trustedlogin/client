<?php
/**
 * Agent access chosen on the Grant form.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Grants;
use TrustedLogin\Agent\Screen;
use TrustedLogin\Client;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * What the form promises, and the grant handle that the site sends in the support access envelope.
 *
 * @group agent
 */
class TrustedLoginAgentEnvelopeTest extends AgentTestCase {

	/**
	 * These tests start before the first agent grant.
	 *
	 * @var bool
	 */
	protected $has_tables = false;

	/**
	 * How many of the four agent tables exist.
	 *
	 * @return int
	 */
	private function count_tables() {
		global $wpdb;

		return count( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( substr( $this->agent->storage()->table( 'x' ), 0, -1 ) ) . '%' ) ) );
	}

	/**
	 * The agent box of the Grant form.
	 *
	 * @param array $settings Changes to the vendor's `agent` settings.
	 *
	 * @return string HTML.
	 */
	private function agent_box( array $settings = array() ) {
		$client = new Client( AgentSite::config( $settings ), false );

		return $client->agent()->screen()->grant_option_html();
	}

	/**
	 * The text next to the tick box.
	 *
	 * @param string $html HTML of the agent box.
	 *
	 * @return string
	 */
	private function tick_box_text( $html ) {
		$this->assertSame( 1, preg_match( '#class="tl-agent-option__toggle">(.*?)</label>#s', $html, $match ) );

		return wp_strip_all_tags( $match[1] );
	}

	/**
	 * The agent grant handle in the last envelope, opened with the vendor's key.
	 *
	 * @param array|null $metadata Metadata to read instead of the envelope's.
	 *
	 * @return array|null Null when there is none.
	 */
	private function handle( $metadata = null ) {
		if ( null === $metadata ) {
			$envelope = end( AgentSite::$envelopes );
			$metadata = $envelope['metaData'];
		}

		if ( ! isset( $metadata['tl_agent'] ) ) {
			return null;
		}

		$handle = json_decode( (string) sodium_crypto_box_seal_open( Codec::b64url_decode( $metadata['tl_agent'] ), AgentSite::box() ), true );

		$this->assertIsArray( $handle, 'The vendor can open it.' );

		return $handle;
	}

	public function test_opening_the_page_creates_no_table_and_shows_no_warning() {
		$html = $this->agent->screen()->grant_option_html();
		$this->agent->screen()->top_html( array(), '' );

		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $html );
		$this->assertTrue( $this->agent->screen()->loopback_ok() );
		$this->assertStringNotContainsString( 'could not reach its own agent address', $html );
		$this->assertSame( 0, $this->count_tables() );
	}

	public function test_opening_the_first_request_link_of_a_site_causes_no_database_error() {
		$this->collect_deliveries();

		$link           = $this->request_link();
		$_GET['tl_req'] = $link['req'];
		$_GET['tl_sig'] = $link['sig'];
		$errors         = $GLOBALS['EZSQL_ERROR'] ?? array();

		$this->assertStringContainsString( 'name="tl_agent_grant"', $this->agent->screen()->request_panel_html() );
		$this->assertSame( $errors, $GLOBALS['EZSQL_ERROR'] ?? array() );
		$this->assertSame( 0, $this->count_tables() );
	}

	public function test_the_box_is_never_ticked_for_the_customer() {
		$ticked = '/<input[^>]*name="tl_agent\[enabled\]"[^>]*checked/';

		foreach ( array( array(), array( 'default_on' => true ) ) as $settings ) {
			$html = $this->agent_box( $settings );

			$this->assertStringContainsString( 'name="tl_agent[enabled]"', $html );
			$this->assertDoesNotMatchRegularExpression( $ticked, $html );
		}
	}

	public function test_the_box_names_who_may_use_the_access() {
		foreach ( array( 'staff', 'bot', 'any' ) as $actors ) {
			$this->assertMatchesRegularExpression( '/\bAI\b.*\bthis site\b|\bthis site\b.*\bAI\b/', $this->tick_box_text( $this->agent_box( array( 'actors' => $actors ) ) ) );
			$this->assertStringNotContainsString( 'Also', $this->tick_box_text( $this->agent_box( array( 'actors' => $actors ) ) ) );
		}

		$staff  = $this->tick_box_text( $this->agent_box( array( 'actors' => 'staff' ) ) );
		$bot    = $this->tick_box_text( $this->agent_box( array( 'actors' => 'bot' ) ) );
		$anyone = $this->tick_box_text( $this->agent_box() );

		$this->assertStringContainsStringIgnoringCase( 'support team', $staff );
		$this->assertStringNotContainsStringIgnoringCase( 'automated', $staff );
		$this->assertStringContainsStringIgnoringCase( 'automated', $bot );
		$this->assertStringNotContainsStringIgnoringCase( 'support team', $bot );
		$this->assertStringContainsStringIgnoringCase( 'support team', $anyone );
		$this->assertStringContainsStringIgnoringCase( 'automated', $anyone );
	}

	/**
	 * @dataProvider actors
	 */
	public function test_the_customer_reads_which_ai_service_gets_the_results( $actors, $has_staff ) {
		$this->collect_deliveries();

		$client         = AgentSite::start( array( 'actors' => $actors ) );
		$screen         = $client->agent()->screen();
		$link           = $this->request_link( array( 'actor_type' => $actors ) );
		$_GET['tl_req'] = $link['req'];
		$_GET['tl_sig'] = $link['sig'];

		foreach ( array( $screen->grant_option_html(), $screen->request_panel_html() ) as $html ) {
			$this->assertStringContainsString( 'read by the AI service Example AI', $html );
			$this->assertStringContainsString( 'href="https://ai.example.com/privacy"', $html );
			$this->assertSame( $has_staff, false !== strpos( $html, 'an AI tool of their own' ) );
		}
	}

	public function actors() {
		return array(
			'staff'  => array( 'staff', true ),
			'bot'    => array( 'bot', false ),
			'anyone' => array( 'any', true ),
		);
	}

	/**
	 * @dataProvider settings_without_a_name
	 */
	public function test_without_the_name_of_the_ai_service_agent_access_is_not_offered( $ai_provider ) {
		$messages = array();
		add_filter( 'trustedlogin/acme-support/logging/enabled', '__return_true' );
		add_action(
			'trustedlogin/acme-support/logging/log',
			static function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);

		$this->client = AgentSite::start( array( 'ai_provider' => $ai_provider ) );

		$this->assertSame( '', $this->client->agent()->screen()->grant_option_html() );
		$this->assertStringContainsString( 'agent/ai_provider', implode( "\n", $messages ) );

		$this->assertIsArray( $this->grant_support_access( array( 'tl-environment' ) ), 'Support access works.' );
		$this->assertNull( $this->handle() );
	}

	public function settings_without_a_name() {
		return array(
			'no setting'   => array( null ),
			'only a link'  => array( array( 'privacy_url' => 'https://ai.example.com/privacy' ) ),
			'an empty name' => array( array( 'name' => ' ' ) ),
			'only a name in text' => array( 'Example AI' ),
		);
	}

	public function test_an_ai_service_without_a_privacy_page_has_no_link() {
		foreach ( array( null, '', 'javascript:alert(1)' ) as $url ) {
			$html = $this->agent_box(
				array(
					'ai_provider' => array(
						'name'        => 'Example AI',
						'privacy_url' => $url,
					),
				)
			);

			$this->assertStringContainsString( 'Example AI', $html );
			$this->assertStringNotContainsString( '<a ', $html );
		}
	}

	public function test_the_box_promises_only_the_ticked_actions_for_72_hours() {
		$html = $this->agent_box();

		$this->assertStringNotContainsStringIgnoringCase( 'read-only', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'read only', $html );
		$this->assertStringContainsStringIgnoringCase( 'only run the actions', $html );
		$this->assertStringContainsString( '72 hours', $html );
		$this->assertMatchesRegularExpression( '#<label>Pause after <select .*</select> without use, counted from the agent&\#039;s first action</label>#s', $html );

		$this->assertLessThanOrEqual( 72 * HOUR_IN_SECONDS, max( Screen::INACTIVITY ) );
		$this->assertLessThanOrEqual( 72 * HOUR_IN_SECONDS, Grants::MAX_INACTIVITY );
		$this->assertStringNotContainsString( 'value="604800"', $html );
	}

	public function test_the_handle_travels_in_the_envelope_sealed_to_the_vendor() {
		$delivery = $this->collect_deliveries();
		$grant    = $this->grant_with_agent( array( 'tl-environment', 'tl-plugins' ), HOUR_IN_SECONDS );
		$handle   = $this->handle();
		$fields   = array_keys( $handle );
		sort( $fields );

		$this->assertSame( 4, $this->count_tables(), 'The first grant creates the tables.' );
		$this->assertTrue( $this->agent->storage()->ready() );

		$this->assertSame( array( 'actor_policy', 'agent_code', 'audience', 'blog_id', 'expires_at', 'grant_id', 'inactivity_seconds', 'key_id', 'ns', 'operations', 'site_url', 'v' ), $fields );
		$this->assertSame( $grant['id'], $handle['grant_id'] );
		$this->assertSame( 'active', $grant['status'] );
		$this->assertSame( $this->support_id(), $grant['support_id'] );

		$envelope = end( AgentSite::$envelopes );

		$this->assertSame( get_site_url(), $envelope['siteUrl'] );
		$this->assertSame( Codec::normalize_audience( get_site_url() ), $handle['site_url'] );
		$this->assertSame( AgentSite::HOME, $handle['audience'] );

		$this->assertSame( 'acme-support', $handle['ns'] );
		$this->assertSame( 1, $handle['v'] );
		$this->assertSame( $this->key['id'], $handle['key_id'] );
		$this->assertSame( HOUR_IN_SECONDS, $handle['inactivity_seconds'] );
		$this->assertSame( array( 'tl-environment', 'tl-plugins' ), array_keys( $handle['operations'] ) );
		$this->assertSame( json_decode( $grant['operations'], true )['tl-plugins'], $handle['operations']['tl-plugins']['hash'] );

		$this->assertSame( 'any', $handle['actor_policy'] );
		$this->assertSame( 'any', $grant['actor_policy'] );

		$this->assertSame( (int) $grant['expires_at'], $handle['expires_at'] );
		$this->assertLessThanOrEqual( time() + 72 * HOUR_IN_SECONDS, $handle['expires_at'] );
		$this->assertGreaterThan( time() + 6 * DAY_IN_SECONDS, (int) $this->support()->get_expiration( $this->support()->get_first() ), 'Support access lasts a week.' );

		$this->assertSame( array(), $delivery->sent, 'Nothing is sent to the vendor directly.' );
	}

	public function test_extending_support_access_sends_the_open_grant_again() {
		$grant = $this->grant_with_agent( array( 'tl-environment', 'tl-plugins' ), HOUR_IN_SECONDS );

		update_user_option( $this->support()->get_first()->ID, 'tl_acme-support_expires', time() + 3 * DAY_IN_SECONDS );
		$extended = $this->grant_support_access();

		$this->assertSame( 'extend', $extended['type'] );
		$this->assertSame( $grant['id'], $this->handle()['grant_id'] );
		$this->assertSame( $grant['expires_at'], $this->grant_row( $grant['id'] )['expires_at'] );
	}

	public function test_support_access_works_when_the_database_refuses_the_agent_tables() {
		$this->before_statement( '/^CREATE TABLE \S+_slots /' );

		$this->assertIsArray( $this->grant_support_access( array( 'tl-environment' ) ) );
		$this->assertNull( $this->handle() );
		$this->assertStringContainsString( 'AI agent access was not added: The agent tables could not be created.', $this->agent->screen()->popup_top_html() );
	}

	public function test_ticking_the_box_again_replaces_the_grant() {
		$first  = $this->grant_with_agent( array( 'tl-environment', 'tl-plugins' ), HOUR_IN_SECONDS );
		$second = $this->grant_with_agent( array( 'tl-environment' ), HOUR_IN_SECONDS );

		$this->assertNotSame( $first['id'], $second['id'] );
		$this->assertSame( $second['id'], $this->handle()['grant_id'] );
		$this->assertSame( 'active', $this->grant_row( $second['id'] )['status'] );
		$this->assertSame( 'ended', $this->grant_row( $first['id'] )['status'] );
		$this->assertSame( 'replaced', $this->grant_row( $first['id'] )['end_reason'] );

		$this->agent->send_end_emails();
		$this->assertSame( array(), $this->mails, 'The customer has just done this, so no email says that it ended.' );
	}

	public function test_granting_without_the_box_after_a_revoke_gives_no_agent_access() {
		$grant = $this->grant_with_agent();
		$this->client->revoke_access( $this->support_id() );

		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
		$this->assertIsArray( $this->grant_support_access() );
		$this->assertNull( $this->handle() );
		$this->assertCount( 1, $this->agent->grants()->all(), 'No agent grant was added.' );
	}

	public function test_nothing_is_granted_when_the_service_refuses_the_envelope() {
		AgentSite::$refuse_envelopes = 500;
		$failed                      = $this->grant_support_access( array( 'tl-environment' ) );

		$this->assertWPError( $failed );
		$this->assertNull( $this->support()->get_first(), 'The support login is removed.' );
		$this->assertSame( 'ended', $this->grant_row( $this->handle()['grant_id'] )['status'] );
	}

	public function test_a_vendor_that_allows_only_its_bot_gets_a_grant_for_its_bot() {
		$this->grant_support_access();

		$client = AgentSite::start( array( 'actors' => 'bot' ) );
		$this->fill_grant_form( array( 'tl-environment' ) );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$handle = $this->handle( $client->agent()->envelope_meta( array() ) );

		$this->assertSame( 'bot', $handle['actor_policy'] );
		$this->assertSame( 'bot', $this->grant_row( $handle['grant_id'] )['actor_policy'] );
	}

	/**
	 * Starts the plugin with one more action, whose description has this length.
	 *
	 * @param int $length Characters.
	 */
	private function start_with_a_long_action( $length ) {
		$hook = 'trustedlogin/acme-support/agent/register_operations';

		remove_all_actions( $hook );
		add_action(
			$hook,
			static function ( $registrar ) use ( $length ) {
				$registrar->add(
					'long-action',
					array(
						'label'         => 'Long',
						'description'   => str_repeat( 'd', $length ),
						'output_schema' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array( 'ok' => array( 'type' => 'boolean' ) ),
						),
						'permission'    => '__return_true',
						'execute'       => '__return_empty_array',
					)
				);
			}
		);

		$this->client = AgentSite::start();
		$this->agent  = $this->client->agent();
	}

	/**
	 * What the page adds up before the customer grants access: the room in the handle that two actions leave.
	 *
	 * @return int Bytes. Less than 0 when they don't fit.
	 */
	private function room_left() {
		$page = new DOMDocument();
		$page->loadHTML( $this->agent->screen()->grant_option_html(), LIBXML_NOERROR );

		$box   = $page->getElementsByTagName( 'div' )->item( 0 );
		$sizes = json_decode( $box->getAttribute( 'data-sizes' ), true );

		return (int) $box->getAttribute( 'data-room' ) - $sizes['long-action'] - $sizes['tl-environment'];
	}

	public function test_a_handle_the_service_would_not_keep_is_not_sealed() {
		$ticked = array( 'long-action', 'tl-environment' );

		$this->start_with_a_long_action( 100 );
		$longest = 100 + $this->room_left();

		$this->start_with_a_long_action( $longest );
		$this->assertSame( 0, $this->room_left() );
		$this->grant_with_agent( $ticked, 3 * DAY_IN_SECONDS );

		$handle = end( AgentSite::$envelopes )['metaData']['tl_agent'];

		$this->assertSame( $ticked, array_keys( $this->handle()['operations'] ) );
		$this->assertLessThanOrEqual( 16384, strlen( json_encode( array( 'tl_agent' => $handle ) ) ) );
		$this->assertGreaterThan( 16380, strlen( json_encode( array( 'tl_agent' => $handle ) ) ) );

		$this->client->revoke_access( 'all' );
		$this->start_with_a_long_action( $longest + 1 );
		$this->assertSame( -1, $this->room_left() );
		$this->assertIsArray( $this->grant_support_access( $ticked, 3 * DAY_IN_SECONDS ), 'Support access works.' );

		$this->assertNull( $this->handle() );
		$this->assertSame( 0, $this->agent->grants()->count_open() );
		$this->assertStringContainsString( 'AI agent access was not added: The actions you ticked are too large', $this->agent->screen()->popup_top_html() );
	}

	/**
	 * Descriptions are not part of what the customer allowed, so an update of the plugin can make them longer.
	 */
	public function test_agent_access_ends_when_it_became_too_large_to_send_again() {
		$this->start_with_a_long_action( 100 );
		$grant = $this->grant_with_agent( array( 'long-action' ) );
		$this->start_with_a_long_action( 20000 );

		// The service still has the envelope with the agent access.
		AgentSite::$refuse_envelopes = 500;
		$this->assertFalse( $this->allow_agent( array( 'long-action' ) )['success'] );
		AgentSite::$refuse_envelopes = 0;
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );

		$this->assertIsArray( $this->grant_support_access() );
		$this->assertNull( $this->handle() );
		$this->assertSame( array( 'ended', 'delivery failed' ), array_values( array_intersect_key( $this->grant_row( $grant['id'] ), array_flip( array( 'status', 'end_reason' ) ) ) ) );
		$this->assertStringContainsString( 'AI agent access ended', $this->agent->screen()->popup_top_html() );
	}

	public function test_agent_access_ends_when_support_access_is_sent_while_the_agent_tables_do_not_work() {
		$storage = $this->agent->storage();
		$grant   = $this->grant_with_agent();

		update_option(
			$storage->option( 'agent_status' ),
			array(
				'ok'         => false,
				'reason'     => 'The database check failed.',
				'checked_at' => time(),
			)
		);
		$this->assertIsArray( $this->grant_support_access() );

		$this->assertNull( $this->handle() );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_agent_access_is_sent_again_after_an_update_changes_the_tables() {
		$grant = $this->grant_with_agent();

		update_option( $this->agent->storage()->option( 'agent_schema' ), '5' );
		$this->assertIsArray( $this->grant_support_access() );

		$this->assertSame( $grant['id'], $this->handle()['grant_id'] );
	}

	public function test_no_agent_grant_lasts_longer_than_72_hours() {
		$this->collect_deliveries();
		$this->grant_support_access();

		$limit     = time() + 72 * HOUR_IN_SECONDS + 5;
		$from_link = $this->grant_from_link();
		$long      = $this->mint( array( 'tl-environment' ), array( 'expires_at' => time() + 10 * DAY_IN_SECONDS ) );

		$this->assertIsArray( $from_link );
		$this->assertLessThanOrEqual( $limit, (int) $from_link['expires_at'], 'Support access lasts a week.' );
		$this->assertLessThanOrEqual( $limit, (int) $long['expires_at'] );
	}
}
