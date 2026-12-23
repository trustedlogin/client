<?php
/**
 * Request links, the customer's controls and who may use them, and removing the agent data.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Link;
use TrustedLogin\Agent\UnavailableDelivery;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * What a customer sees and does on the Grant Support Access page.
 *
 * @group agent
 */
class TrustedLoginAgentGrantTest extends AgentTestCase {

	/**
	 * The Grant Support Access page, with a request link when one is given.
	 *
	 * @param array|null $link Link.
	 *
	 * @return string HTML.
	 */
	private function page( ?array $link = null ) {
		if ( $link ) {
			$_GET['tl_req'] = $link['req'];
			$_GET['tl_sig'] = $link['sig'];
		}

		$form = AgentSite::property( AgentSite::property( $this->client, 'admin' ), 'form' );
		$html = $form->get_auth_screen();
		$_GET = array();

		return $html;
	}

	/**
	 * Checks a link against the vendor's published keys.
	 *
	 * @param array $link Link.
	 *
	 * @return array|WP_Error
	 */
	private function verify( array $link ) {
		return Link::verify( $this->agent, $link['req'], $link['sig'], $this->agent->keys()->fetch(), time() );
	}

	/**
	 * Creates a user with these capabilities only and logs them in.
	 *
	 * @param string[] $capabilities Capabilities.
	 *
	 * @return int User ID.
	 */
	private function log_in_with( array $capabilities ) {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );

		array_map( array( $user, 'add_cap' ), $capabilities );
		wp_set_current_user( $user->ID );

		return $user->ID;
	}

	public function test_the_key_list_is_fetched_with_the_sdk_user_agent() {
		$this->assertIsArray( $this->agent->keys()->fetch() );

		$request = end( AgentSite::$requests );

		$this->assertStringContainsString( '/trustedlogin/v1/signature_keys', $request['url'] );
		$this->assertStringStartsWith( 'TrustedLogin-SDK/', $request['args']['user-agent'] );
	}

	public function test_a_signed_link_is_accepted_with_the_vendors_key() {
		$link = $this->verify( $this->request_link() );

		$this->assertIsArray( $link );
		$this->assertSame( $this->key['public_key'], $link['key_pub'] );
	}

	public function test_a_link_for_another_site_is_refused_and_names_that_site() {
		$refused = $this->verify( $this->request_link( array( 'audience' => 'https://staging.example.com' ) ) );

		$this->assertWPError( $refused );
		$this->assertStringContainsString( 'https://staging.example.com', $refused->get_error_message() );
	}

	public function test_a_link_is_refused_when_it_is_old_unknown_or_changed() {
		$retired = self::new_key();
		$this->publish_keys( $this->key, $retired );

		$expired = $this->verify( $this->request_link( array( 'expires_at' => time() - 1 ) ) );
		$unknown = $this->verify( $this->request_link( array( 'operations' => array( 'tl-environment', 'drop-tables' ) ) ) );

		$this->assertWPError( $expired );
		$this->assertSame( 'link_expired', $expired->get_error_code() );
		$this->assertWPError( $unknown );
		$this->assertSame( 'link_operation', $unknown->get_error_code() );

		$this->assertWPError( $this->verify( $this->request_link( array( 'expires_at' => time() + 3 * DAY_IN_SECONDS ) ) ), 'A link works for at most 24 hours.' );
		$this->assertWPError( $this->verify( $this->request_link( array( 'ns' => 'other-vendor' ) ) ), 'It is for this vendor.' );
		$this->assertWPError( $this->verify( $this->request_link( array(), $retired ) ), 'Its key is active.' );
		$this->assertWPError( $this->verify( $this->request_link( array( 'key_id' => $this->key['id'] ), self::new_key() ) ), 'Its key is on the list.' );

		$changed        = $this->request_link();
		$changed['req'] = Codec::b64url_encode( Codec::canonical_json( array_merge( $changed['payload'], array( 'operations' => array( 'tl-plugins' ) ) ) ) );

		$this->assertWPError( $this->verify( $changed ), 'It is as the vendor signed it.' );
	}

	/**
	 * The vendor signed each of these links. A mistake in the vendor's code must not reach the customer as an error of PHP.
	 *
	 * @dataProvider mistakes_in_a_link
	 */
	public function test_a_link_with_a_mistake_is_refused( array $changes ) {
		$refused = $this->verify( $this->request_link( $changes ) );

		$this->assertWPError( $refused );
		$this->assertSame( 'link_invalid', $refused->get_error_code() );
	}

	public function mistakes_in_a_link() {
		return array(
			'another version'               => array( array( 'v' => 2 ) ),
			'a version that is text'        => array( array( 'v' => '1' ) ),
			'a short request ID'            => array( array( 'request_id' => 'abc' ) ),
			'a short run'                   => array( array( 'run_ref' => 'abc' ) ),
			'someone else'                  => array( array( 'actor_type' => 'admin' ) ),
			'a time that is text'           => array( array( 'duration_minutes' => '60' ) ),
			'an end that is text'           => array( array( 'expires_at' => (string) ( time() + 60 ) ) ),
			'one action as text'            => array( array( 'operations' => 'tl-environment' ) ),
			'no action'                     => array( array( 'operations' => array() ) ),
			'actions with names'            => array( array( 'operations' => array( 'first' => 'tl-environment' ) ) ),
			'a reason that is a list'       => array( array( 'reason' => array( 'x' ) ) ),
			'a reference that is a number'  => array( array( 'reference' => 5 ) ),
			'an address that is a list'     => array( array( 'audience' => array( 'x' ) ) ),
			'a key ID that is not from hex' => array( array( 'key_id' => 'the newest one' ) ),
		);
	}

	public function test_a_link_without_one_of_its_parts_is_refused() {
		$payload = $this->request_link()['payload'];
		$left    = array_diff_key( $payload, array( 'vendor_website' => 1 ) );

		$this->assertCount( 12, $left );
		$this->assertIsArray( $this->verify( $this->signed( $left ) ), 'The other parts are all it needs.' );

		foreach ( array_keys( $left ) as $part ) {
			$refused = $this->verify( $this->signed( array_diff_key( $left, array( $part => 1 ) ) ) );

			$this->assertWPError( $refused, $part );
			$this->assertSame( 'link_invalid', $refused->get_error_code(), $part );
		}
	}

	/**
	 * Signs any payload as a request link.
	 *
	 * @param mixed $payload Payload.
	 *
	 * @return array{req: string, sig: string}
	 */
	private function signed( $payload ) {
		$req = Codec::b64url_encode( Codec::canonical_json( $payload ) );

		return array(
			'req' => $req,
			'sig' => Codec::b64url_encode( sodium_crypto_sign_detached( "TL-AGENT-LINK-1\n" . $req, $this->key['secret'] ) ),
		);
	}

	public function test_a_link_that_was_cut_off_is_refused() {
		$link = $this->request_link();

		foreach ( array(
			$this->signed( 'text' ),
			array_merge( $link, array( 'req' => '' ) ),
			array_merge( $link, array( 'req' => $link['req'] . '=' ) ),
			array_merge( $link, array( 'sig' => '' ) ),
			array_merge( $link, array( 'sig' => substr( $link['sig'], 0, 40 ) ) ),
		) as $cut ) {
			$refused = $this->verify( $cut );

			$this->assertWPError( $refused );
			$this->assertSame( 'link_invalid', $refused->get_error_code() );
		}
	}

	public function test_a_link_works_for_a_day_at_most() {
		$now  = time();
		$code = function ( $expires_at ) use ( $now ) {
			$link   = $this->request_link( array( 'expires_at' => $expires_at ) );
			$result = Link::verify( $this->agent, $link['req'], $link['sig'], $this->agent->keys()->fetch(), $now );

			return is_wp_error( $result ) ? $result->get_error_code() : 'taken';
		};

		$this->assertSame( 'link_expired', $code( $now ) );
		$this->assertSame( 'taken', $code( $now + 1 ) );
		$this->assertSame( 'taken', $code( $now + DAY_IN_SECONDS + 60 ), 'The clock of the vendor may be a minute fast.' );
		$this->assertSame( 'link_invalid', $code( $now + DAY_IN_SECONDS + 61 ) );
	}

	/**
	 * @dataProvider reasons_not_to_grant
	 */
	public function test_no_grant_is_made_without( callable $grant, $code ) {
		$this->collect_deliveries();

		$refused = $grant->bindTo( $this, self::class )();

		$this->assertWPError( $refused );
		$this->assertSame( $code, $refused->get_error_code() );
		$this->assertSame( array(), $this->agent->grants()->all() );
	}

	public function reasons_not_to_grant() {
		return array(
			'a ticked action'       => array(
				function () {
					return $this->agent->grant( $this->verify( $this->request_link() ), array(), DAY_IN_SECONDS );
				},
				'no_operations',
			),
			'an action of the site' => array(
				function () {
					$link = $this->verify( $this->request_link() );

					return $this->agent->grant( array_merge( $link, array( 'operations' => array( 'gone' ) ) ), array( 'gone' ), DAY_IN_SECONDS );
				},
				'unknown_operation',
			),
			'a support login'       => array(
				function () {
					return $this->agent->grant_with_support( array( 'tl-environment' ), DAY_IN_SECONDS );
				},
				'no_support_access',
			),
			'a working database'    => array(
				function () {
					update_option(
						$this->agent->storage()->option( 'agent_status' ),
						array(
							'ok'         => false,
							'reason'     => 'The database check failed.',
							'checked_at' => time(),
						)
					);

					return $this->grant_from_link();
				},
				'not_configured',
			),
		);
	}

	public function test_no_grant_is_made_when_the_vendor_cannot_get_it() {
		$refused = $this->grant_from_link();

		$this->assertWPError( $refused );
		$this->assertSame( 'delivery_unavailable', $refused->get_error_code() );
		$this->assertSame( array(), $this->agent->grants()->all() );
	}

	public function test_the_page_shows_what_the_link_asks_for() {
		$this->collect_deliveries();

		$html = $this->page( $this->request_link() );

		$this->assertStringContainsString( 'id="tl-agent-request"', $html );
		$this->assertStringContainsString( 'class="tl-acme-support-auth ', $html );
		$this->assertLessThan( strpos( $html, 'class="tl-acme-support-auth ' ), strpos( $html, 'id="tl-agent-request"' ), 'The request is above the support login form.' );

		$this->assertStringContainsString( 'button-trustedlogin-acme-support', $html );
		$this->assertStringContainsString( 'Grant Acme Access', $html, 'The support login button is still there.' );

		$this->assertStringContainsString( 'Read the site environment', $html );
		$this->assertStringContainsString( 'Read Acme settings', $html );
		$this->assertMatchesRegularExpression( '/value="tl-environment" checked="checked"/', $html );

		if ( ! is_multisite() ) {
			$this->assertStringContainsString( 'Read recent PHP errors', $html );
			$this->assertMatchesRegularExpression( '/value="tl-php-errors" aria-describedby="[^"]*" \/>/', $html, 'A sensitive action is not ticked.' );
			$this->assertMatchesRegularExpression( '/value="tl-site-health" aria-describedby="[^"]*" \/>/', $html );
			$this->assertStringContainsString( 'cleaning cannot be perfect', $html );
			$this->assertStringContainsString( 'Other plugins can add their own data to this report.', $html );
		}

		$this->assertStringContainsString( 'settings page is blank', $html );
		$this->assertStringContainsString( 'TICKET-LINK', $html );
		$this->assertStringContainsString( 'Access lasts until ' . wp_date( get_option( 'date_format' ), time() + HOUR_IN_SECONDS ), $html );
		$this->assertStringNotContainsString( 'name="duration"', $html );
		$this->assertMatchesRegularExpression( '/name="inactivity".*value="86400" selected/s', $html );
		$this->assertStringContainsString( 'value="3600"', $html );
		$this->assertStringContainsString( 'value="259200"', $html );
		$this->assertStringNotContainsString( 'value="604800"', $html );
	}

	public function test_the_request_promises_only_the_ticked_actions() {
		$this->collect_deliveries();

		$link           = $this->request_link( array( 'actor_type' => 'staff' ) );
		$_GET['tl_req'] = $link['req'];
		$_GET['tl_sig'] = $link['sig'];
		$html           = $this->agent->screen()->request_panel_html();

		$this->assertStringContainsString( 'id="tl-agent-request"', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'read only', $html );
		$this->assertStringNotContainsStringIgnoringCase( 'read-only', $html );
		$this->assertStringContainsStringIgnoringCase( 'only run the actions', $html );
	}

	public function test_the_page_warns_only_when_the_site_cannot_reach_its_agent_address() {
		$warning = 'could not reach its own agent address';

		$this->collect_deliveries();

		$this->assertTrue( $this->agent->screen()->loopback_ok() );
		$this->assertStringNotContainsString( $warning, $this->page( $this->request_link() ) );

		$block = static function ( $answer, $args, $url ) {
			return 0 === strpos( $url, AgentSite::HOME ) ? new WP_Error( 'blocked', 'Blocked.' ) : $answer;
		};
		add_filter( 'pre_http_request', $block, PHP_INT_MAX, 3 );

		$this->assertFalse( $this->agent->screen()->loopback_ok() );
		$this->assertStringNotContainsString( $warning, $this->page( $this->request_link() ), 'The result is kept for some minutes.' );
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '%tl_agent_checks%'" );
		wp_cache_flush();
		$this->assertStringContainsString( $warning, $this->page( $this->request_link() ) );
	}

	public function test_without_a_link_the_page_has_no_request() {
		$this->assertStringNotContainsString( 'id="tl-agent-request"', $this->page() );
	}

	public function test_granting_from_a_link_allows_only_ticked_and_requested_actions() {
		$this->collect_deliveries();

		$link  = $this->verify( $this->request_link() );
		$grant = $this->agent->grant( $link, array( 'tl-environment', 'get-settings', 'not-requested' ), DAY_IN_SECONDS );

		$this->assertIsArray( $grant );
		$this->assertSame( 'active', $grant['status'] );

		$operations = json_decode( $grant['operations'], true );

		$this->assertSame( array( 'tl-environment', 'get-settings' ), array_keys( $operations ) );
		$this->assertSame( $this->agent->registry()->get( 'get-settings' )['hash'], $operations['get-settings'] );
		$this->assertSame( $this->key['id'], $grant['key_id'] );
		$this->assertSame( $this->key['public_key'], $grant['key_pub'] );
		$this->assertSame( 2, $this->count_rows( 'slots', $grant['id'] ) );
		$this->assertSame( array( 'grant(granted)' ), $this->event_names( $grant['id'] ) );
		$this->assertSame( 'https://tl-customer.test', $grant['audience'] );

		$this->assertEqualsWithDelta( HOUR_IN_SECONDS, $grant['expires_at'] - $grant['created_at'], 2, 'It lasts as long as the link asks for.' );
		$this->assertSame( DAY_IN_SECONDS, (int) $grant['inactivity_seconds'] );
		$this->assertSame( '', (string) $grant['support_id'] );
	}

	/**
	 * @dataProvider durations
	 */
	public function test_a_link_grant_lasts_no_longer_than_the_link_asks_for( $minutes, $has_support, $hours ) {
		$this->collect_deliveries();

		if ( $has_support ) {
			$this->grant_support_access();
		}

		$grant = $this->grant_from_link( array( 'duration_minutes' => $minutes ) );

		$this->assertEqualsWithDelta( $hours * HOUR_IN_SECONDS, $grant['expires_at'] - $grant['created_at'], 2 );
	}

	public function durations() {
		return array(
			'one hour'                         => array( 60, false, 1 ),
			'one hour, with support access'    => array( 60, true, 1 ),
			'three days'                       => array( 4320, false, 24 ),
			'three days, with support access'  => array( 4320, true, 72 ),
			'a month, with support access'     => array( 43200, true, 72 ),
		);
	}

	public function test_agent_access_has_no_extend() {
		$grant  = $this->mint();
		$before = $this->grant_row( $grant['id'] )['expires_at'];

		$this->assertStringNotContainsString( 'tl_agent_extend', $this->agent->screen()->top_html( array(), '' ) );

		$this->post_agent_form( 'extend', $grant['id'] );

		$this->assertSame( $before, $this->grant_row( $grant['id'] )['expires_at'] );
	}

	public function test_the_vendor_gets_the_grant_sealed_to_its_key() {
		$delivery = $this->collect_deliveries();
		$link     = $this->verify( $this->request_link() );
		$grant    = $this->agent->grant( $link, array( 'tl-environment', 'get-settings' ), DAY_IN_SECONDS );

		$this->assertCount( 1, $delivery->sent );
		$this->assertSame( 'acme-support', $delivery->sent[0]['ns'] );

		$text = (string) sodium_crypto_box_seal_open( $delivery->sent[0]['sealed'], AgentSite::box() );
		$data = json_decode( $text, true );

		$this->assertIsArray( $data );
		$this->assertSame( Codec::canonical_json( json_decode( $text ) ), $text );
		$this->assertSame( array( 'audience', 'blog_id', 'expires_at', 'grant_id', 'inactivity_seconds', 'key_id', 'ns', 'operations', 'request_id', 'run_ref', 'v' ), array_keys( $data ) );
		$this->assertSame( $grant['id'], $data['grant_id'] );
		$this->assertSame( $link['run_ref'], $data['run_ref'] );
		$this->assertSame( 1, $data['blog_id'] );
		$this->assertSame( array( 'description', 'hash', 'input_schema', 'label', 'sensitive' ), array_keys( $data['operations']['tl-environment'] ) );
		$this->assertStringContainsString( '"input_schema":{}', $text );
	}

	public function test_a_link_works_once() {
		$this->collect_deliveries();

		$request = $this->request_link();
		$link    = $this->verify( $request );

		$this->assertIsArray( $this->agent->grant( $link, array( 'tl-environment' ), DAY_IN_SECONDS ) );

		$again = $this->verify( $request );

		$this->assertWPError( $again );
		$this->assertSame( 'request_used', $again->get_error_code() );
		$this->assertWPError( $this->agent->grant( $link, array( 'tl-environment' ), DAY_IN_SECONDS ) );
	}

	public function test_a_link_that_two_people_use_at_once_works_once() {
		$this->collect_deliveries();

		$request = array( 'request_id' => Codec::random_id() );
		$other   = null;

		$this->before_statement(
			'/^INSERT INTO `?\S+_grants/',
			function () use ( $request, &$other ) {
				$other = $this->mint( array( 'tl-environment' ), $request );
			}
		);

		$late = $this->grant_from_link( $request );

		$this->assertWPError( $late );
		$this->assertSame( 'request_used', $late->get_error_code() );
		$this->assertSame( array( $other['id'] ), wp_list_pluck( $this->agent->grants()->all(), 'id' ) );
	}

	public function test_a_grant_that_would_already_be_over_is_not_made() {
		$over = $this->agent->grants()->mint(
			array(
				'expires_at'         => time(),
				'inactivity_seconds' => HOUR_IN_SECONDS,
			)
		);

		$this->assertWPError( $over );
		$this->assertSame( 'expired', $over->get_error_code() );
		$this->assertSame( array(), $this->agent->grants()->all() );
	}

	public function test_a_grant_the_database_did_not_save_says_so() {
		$this->collect_deliveries();
		$link = $this->verify( $this->request_link() );

		foreach ( array(
			'from the Grant form' => function () {
				return $this->agent->grant_with_support( array( 'tl-environment' ), DAY_IN_SECONDS );
			},
			'from a request link' => function () use ( $link ) {
				return $this->agent->grant( $link, array( 'tl-environment' ), DAY_IN_SECONDS );
			},
		) as $how => $grant ) {
			$this->grant_support_access();
			$this->before_statement( '/^INSERT INTO `?\S+_grants`? /' );

			$error = $grant();

			$this->assertWPError( $error, $how );
			$this->assertSame( 'not_saved', $error->get_error_code(), $how );
			$this->assertStringContainsString( 'could not save', $error->get_error_message(), $how );
			$this->assertIsArray( $grant(), 'It works the next time.' );
		}
	}

	/**
	 * @dataProvider parts_of_a_grant
	 */
	public function test_a_grant_without_all_its_parts_is_not_made( $table ) {
		$this->collect_deliveries();
		$this->grant_support_access();
		$this->before_statement( '/^INSERT INTO `?\S+_' . $table . '`? /' );

		$error = $this->agent->grant_with_support( array( 'tl-environment' ), DAY_IN_SECONDS );

		$this->assertWPError( $error );
		$this->assertSame( 'not_saved', $error->get_error_code() );

		foreach ( array( 'grants', 'slots', 'events' ) as $name ) {
			$this->assertSame( 0, (int) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$this->agent->storage()->table( $name )}" ), $name );
		}

		$grant = $this->agent->grant_with_support( array( 'tl-environment' ), DAY_IN_SECONDS );
		$this->assertIsArray( $grant, 'It works the next time.' );
	}

	public function parts_of_a_grant() {
		return array(
			'a slot'               => array( 'slots' ),
			'the line in the log'  => array( 'events' ),
		);
	}

	public function test_a_grant_that_did_not_reach_the_vendor_ends() {
		global $wpdb;

		$this->collect_deliveries( new WP_Error( 'delivery_failed', 'x' ) );
		$link = $this->verify( $this->request_link() );

		$this->assertWPError( $this->agent->grant( $link, array( 'tl-environment' ), DAY_IN_SECONDS ) );

		$grant = $wpdb->get_row( $wpdb->prepare( "SELECT status, end_reason FROM {$this->agent->storage()->table( 'grants' )} WHERE request_id = %s", $link['request_id'] ), ARRAY_A );

		$this->assertSame(
			array(
				'status'     => 'ended',
				'end_reason' => 'delivery failed',
			),
			$grant
		);
	}

	public function test_a_request_link_changes_nothing_on_a_site_that_cannot_deliver_it() {
		$request = $this->request_link();
		$html    = $this->page( $request );

		$this->assertInstanceOf( UnavailableDelivery::class, $this->agent->delivery(), 'The tests run as a production site.' );
		$this->assertStringContainsString( 'cannot be used on this site yet', $html );
		$this->assertStringNotContainsString( 'name="tl_agent_grant"', $html );

		$fields = array(
			'tl_req'     => $request['req'],
			'tl_sig'     => $request['sig'],
			'operations' => array( 'tl-environment' ),
		);
		$this->post_agent_form( 'grant', '', $fields );

		$this->assertStringContainsString( 'cannot be used on this site yet', $this->page() );
		$this->assertSame( array(), $this->agent->grants()->all() );
		$this->assertSame( array(), $this->mails );

		$this->collect_deliveries();
		$this->post_agent_form( 'grant', '', $fields );

		$this->assertCount( 1, $this->agent->grants()->all(), 'The link was not used up.' );
	}

	public function test_a_customer_can_pause_resume_and_end_a_grant() {
		$grants = $this->agent->grants();
		$id     = $this->mint()['id'];
		$status = function () use ( $id ) {
			return $this->grant_row( $id )['status'];
		};

		$this->assertTrue( $grants->pause( $id, 'customer' ) );
		$this->assertSame( 'paused', $status() );
		$this->assertFalse( $grants->pause( $id, 'customer' ), 'A paused grant is not paused again.' );
		$this->assertTrue( $grants->resume( $id ) );
		$this->assertSame( 'active', $status() );

		$this->assertTrue( $grants->end( $id, 'customer' ) );
		$this->assertSame( 'ended', $status() );

		$this->assertFalse( $grants->resume( $id ) );
		$this->assertFalse( $grants->pause( $id, 'customer' ) );
		$this->assertFalse( $grants->end( $id, 'again' ), 'An ended grant stays as it is.' );

		$events = $this->event_names( $id );

		$this->assertContains( 'pause(customer)', $events );
		$this->assertContains( 'resume(customer)', $events );
		$this->assertContains( 'end(customer)', $events );
		$this->assertSame( 4, (int) $this->grant_row( $id )['epoch'], 'Pause, resume and end each raise the epoch.' );
	}

	public function test_only_the_grant_capability_allows_granting() {
		$capability = $this->agent->grant_capability();

		$this->assertTrue( current_user_can( $capability ) );

		add_filter(
			'trustedlogin/acme-support/agent/grant_capability',
			static function () {
				return 'do_not_allow';
			}
		);

		$this->assertFalse( current_user_can( $capability ) );
		$this->assertTrue( $this->agent->current_user_can_stop(), 'An administrator can still stop access.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( current_user_can( $capability ) );
		$this->assertFalse( $this->agent->current_user_can_stop() );
	}

	public function test_an_editor_cannot_grant() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertFalse( current_user_can( $this->agent->grant_capability() ) );
	}

	public function test_ending_needs_manage_options_and_resuming_needs_the_grant_capability() {
		add_filter(
			'trustedlogin/acme-support/agent/grant_capability',
			static function () {
				return 'do_not_allow';
			}
		);

		$ended = $this->mint()['id'];
		$page  = $this->post_agent_form( 'end', $ended );

		$this->assertSame( 'ended', $this->grant_row( $ended )['status'] );
		$this->assertStringContainsString( 'page=grant-acme-support-access', $page );

		$paused = $this->mint()['id'];
		$this->agent->grants()->pause( $paused, 'customer' );
		$this->post_agent_form( 'resume', $paused );

		$this->assertSame( 'paused', $this->grant_row( $paused )['status'] );

		remove_all_filters( 'trustedlogin/acme-support/agent/grant_capability' );
		$this->post_agent_form( 'resume', $paused );

		$this->assertSame( 'active', $this->grant_row( $paused )['status'] );
	}

	public function test_the_page_has_one_list_with_the_agent_grants() {
		$this->mint();
		$html = $this->page();

		$this->assertSame( 1, substr_count( $html, 'id="tl-agent-access-list"' ) );

		foreach ( array( 'TICKET-1', '>AI agent<', 'name="tl_agent_pause"', '<summary>Call log', 'tl-agent-revoke-all', 'revoke-tl=acme-support' ) as $part ) {
			$this->assertStringContainsString( $part, $html );
		}
	}

	public function test_a_user_who_cannot_create_users_sees_only_agent_access() {
		$this->mint();
		$this->log_in_with( array( 'manage_options' ) );
		$html = $this->page( $this->request_link() );

		foreach ( array( 'TICKET-1', 'name="tl_agent_end"', 'name="tl_agent_end_all"' ) as $part ) {
			$this->assertStringContainsString( $part, $html );
		}

		foreach ( array( 'button-trustedlogin-acme-support', 'tl-acme-support-auth__body', 'revoke-tl=' ) as $part ) {
			$this->assertStringNotContainsString( $part, $html );
		}
	}

	public function test_a_user_who_cannot_manage_options_sees_and_changes_no_agent_access() {
		update_site_option( 'add_new_users', 1 );

		$grant = $this->mint();
		$this->log_in_with( array( 'create_users', 'delete_users', 'list_users' ) );
		$html = $this->page( $this->request_link() );

		$this->assertStringContainsString( 'button-trustedlogin-acme-support', $html );
		$this->assertStringContainsString( 'You do not have permission to grant agent access', $html );
		$this->assertStringNotContainsString( 'TICKET-1', $html );
		$this->assertStringNotContainsString( 'id="tl-agent-request"', $html );

		$this->post_agent_form( 'end', $grant['id'] );

		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );

		do_action( 'trustedlogin/acme-support/access/revoke', 'all' );

		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'], 'Revoke all leaves what this user cannot stop.' );
	}

	public function test_revoke_all_ends_active_and_paused_agent_grants() {
		$active = $this->mint()['id'];
		$paused = $this->mint()['id'];
		$this->agent->grants()->pause( $paused, 'customer' );

		do_action( 'trustedlogin/acme-support/access/revoke', 'all' );

		$this->assertSame( 'ended', $this->grant_row( $active )['status'] );
		$this->assertSame( 'ended', $this->grant_row( $paused )['status'] );
		$this->assertContains( 'end(customer)', $this->event_names( $paused ) );
	}

	public function test_end_all_agent_access_works_without_create_users() {
		$grant = $this->mint();
		$this->log_in_with( array( 'manage_options' ) );
		$this->post_agent_form( 'end_all' );

		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_open_grants_are_listed_before_the_newest_50_ended_ones() {
		global $wpdb;

		$open = $this->mint()['id'];
		$this->change_grant( $open, array( 'created_at' => time() - HOUR_IN_SECONDS ) );

		for ( $i = 0; $i < 51; $i++ ) {
			$this->mint();
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$this->agent->storage()->table( 'grants' )} SET status = 'ended', ended_at = %d, end_emailed = 1 WHERE id <> %s", time(), $open ) );

		$html = $this->agent->screen()->top_html( array(), '' );

		$this->assertStringContainsString( 'data-grant="' . $open . '" data-status="active"', $html );
		$this->assertStringContainsString( 'name="tl_agent_end_all"', $html );
	}

	public function test_end_all_says_when_access_could_not_be_ended() {
		global $wpdb;

		$grant = $this->mint();
		$fail  = static function ( $query ) {
			return false !== strpos( $query, "SET status = 'ended'" ) ? 'UPDATE nowhere_at_all SET a = 1' : $query;
		};

		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $fail );
		$this->post_agent_form( 'end_all' );
		remove_filter( 'query', $fail );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );

		$html = $this->agent->screen()->top_html( array(), '' );

		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( 'Agent access ended.', $html );

		$this->post_agent_form( 'end_all' );
		$this->assertStringContainsString( 'Agent access ended.', $this->agent->screen()->top_html( array(), '' ) );
	}

	public function test_the_old_page_address_redirects_with_its_link() {
		$_GET = array(
			'page'   => 'trustedlogin-agent-acme-support',
			'tl_req' => 'abc',
			'tl_sig' => 'def',
		);

		$this->assertSame(
			'https://tl-customer.test/wp-admin/admin.php?page=grant-acme-support-access&tl_req=abc&tl_sig=def',
			$this->redirect_of( array( $this->agent->screen(), 'redirect_legacy_page' ) )
		);
	}

	public function test_a_request_link_to_the_front_end_opens_the_page() {
		$visit = static function () {
			do_action( 'template_redirect' );
		};
		remove_action( 'template_redirect', 'redirect_canonical' );

		$_GET = array(
			'page'   => 'trustedlogin-agent-acme-support',
			'tl_req' => 'abc',
			'tl_sig' => 'def',
		);

		// WordPress can be in a folder of its own, which the vendor doesn't know.
		$this->assertSame( 'https://tl-customer.test/wp-admin/admin.php?page=grant-acme-support-access&tl_req=abc&tl_sig=def', $this->redirect_of( $visit ) );

		$_GET['page'] = '2';

		$this->assertSame( '', $this->redirect_of( $visit ), 'Other pages stay as they are.' );
	}

	public function test_uninstall_removes_the_tables_and_options() {
		global $wpdb;

		$storage = $this->agent->storage();
		$removed = $this->agent->uninstall();

		$this->assertSame( 4, $removed['tables'] );
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $storage->table( 'grants' ) ) ) ) );
		$this->assertSame( 0, (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $storage->option( '' ) ) . '%' ) ) );
		$this->assertFalse( $storage->ready() );
		$this->assertSame( '', $storage->install() );
		$this->assertTrue( $storage->ready(), 'The tables can be created again.' );
	}
}
