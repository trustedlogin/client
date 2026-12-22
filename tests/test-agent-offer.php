<?php
/**
 * When the agent box is offered, and what the page does to find out.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The Grant page tests the site and the vendor before it offers agent access.
 *
 * @group agent
 */
class TrustedLoginAgentOfferTest extends AgentTestCase {

	/**
	 * These tests start before the first agent grant.
	 *
	 * @var bool
	 */
	protected $has_tables = false;

	/**
	 * The Grant Support Access page.
	 *
	 * @return string HTML.
	 */
	private function page() {
		return AgentSite::property( AgentSite::property( $this->client, 'admin' ), 'form' )->get_auth_screen();
	}

	/**
	 * How many requests of this process had a text in their address.
	 *
	 * @param string $text Text.
	 *
	 * @return int
	 */
	private function count_requests( $text ) {
		return count(
			array_filter(
				AgentSite::$requests,
				static function ( $request ) use ( $text ) {
					return false !== strpos( $request['url'], $text );
				}
			)
		);
	}

	public function test_the_page_tests_the_site_and_the_vendor_once_in_ten_minutes() {
		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $this->page() );
		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $this->page() );

		$this->assertSame( 1, $this->count_requests( AgentSite::HOME ) );
		$this->assertSame( 1, $this->count_requests( 'signature_keys' ) );
	}

	/**
	 * @dataProvider vendors_without_a_key
	 */
	public function test_the_box_is_not_offered_when_the_vendor_publishes_no_active_key( $answer ) {
		add_filter(
			'pre_http_request',
			static function ( $given, $args, $url ) use ( $answer ) {
				return false !== strpos( urldecode( $url ), 'signature_keys' ) ? $answer : $given;
			},
			PHP_INT_MAX,
			3
		);

		$html = $this->page();

		$this->assertStringNotContainsString( 'name="tl_agent[enabled]"', $html );
		$this->assertStringContainsString( 'data-access="grant"', $html, 'Support access can be granted.' );
	}

	public function vendors_without_a_key() {
		$response = static function ( $status, array $body ) {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( $body ),
				'response' => array(
					'code'    => $status,
					'message' => '',
				),
				'cookies'  => array(),
			);
		};

		return array(
			'its Connector is older'     => array( $response( 404, array( 'code' => 'rest_no_route' ) ) ),
			'it does not answer'         => array( new WP_Error( 'http_request_failed', 'Timed out.' ) ),
			'its list has no active key' => array(
				$response(
					200,
					array(
						'generated_at' => time() + 30,
						'keys'         => array(),
					)
				),
			),
		);
	}

	public function test_the_box_is_not_offered_when_support_access_cannot_be_granted() {
		add_filter(
			'pre_http_request',
			static function ( $given, $args, $url ) {
				return false !== strpos( urldecode( $url ), 'public_key' ) ? new WP_Error( 'http_request_failed', 'Timed out.' ) : $given;
			},
			PHP_INT_MAX,
			3
		);

		$html = $this->page();

		$this->assertStringNotContainsString( 'data-access="grant"', $html );
		$this->assertStringNotContainsString( 'name="tl_agent[enabled]"', $html );
	}

	public function test_the_popup_on_the_login_page_offers_the_agent_too() {
		$GLOBALS['wp_actions']['login_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$_GET['ns']                          = AgentSite::NS;

		try {
			$before = $this->page();
			$grant  = $this->grant_with_agent();
			$open   = $this->page();
			$this->agent->grants()->end( $grant['id'], 'customer' );
			$this->agent->screen()->flash( 'error', 'AI agent access was not added: x' );
			$ended = $this->page();
		} finally {
			unset( $GLOBALS['wp_actions']['login_init'] );
		}

		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $before );
		$this->assertStringNotContainsString( 'name="tl_agent[enabled]"', $open );
		$this->assertStringContainsString( 'Allow AI agent access', $ended );
		$this->assertStringContainsString( 'AI agent access was not added: x', $ended );
		$this->assertStringContainsString( 'tl-client-revoke-button', $open, 'It shows support access as it did.' );
		$this->assertStringNotContainsString( 'tl-agent-access-list', $open );
	}

	public function test_opening_the_page_leaves_no_option_behind() {
		global $wpdb;

		$this->page();

		$this->assertSame( array(), $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $this->agent->storage()->option( '' ) ) . '%' ) ) );
	}
}
