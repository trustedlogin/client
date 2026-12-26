<?php
/**
 * The site address an agent grant is for.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Link;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The vendor's site signs each call for this address and sends it there.
 *
 * @group agent
 */
class TrustedLoginAgentAddressTest extends AgentTestCase {

	/**
	 * Gives the site other addresses.
	 *
	 * @param string $home     Site address.
	 * @param string $site_url WordPress address.
	 */
	private function move_site_to( $home, $site_url ) {
		foreach ( array(
			'home'    => $home,
			'siteurl' => $site_url,
		) as $option => $address ) {
			add_filter(
				'pre_option_' . $option,
				static function () use ( $address ) {
					return $address;
				},
				20
			);
		}
	}

	/**
	 * Adds a language to the site address, as translation plugins do, outside of wp-admin and its AJAX requests.
	 */
	private function add_language_to_address() {
		add_filter(
			'home_url',
			static function ( $url ) {
				return wp_doing_ajax() ? $url : str_replace( AgentSite::HOME, AgentSite::HOME . '/en', $url );
			}
		);
	}

	public function test_a_translation_plugin_does_not_change_the_address_of_a_grant() {
		$this->add_language_to_address();

		$grant = $this->grant_with_agent();

		$this->assertSame( AgentSite::HOME . '/en/', home_url( '/' ) );
		$this->assertSame( AgentSite::HOME, $grant['audience'] );

		$answer = $this->call( array_merge( $grant, array( 'run_ref' => 'run-1' ) ) );

		$this->assertSame( 200, $answer[0], $answer[2] );
	}

	public function test_a_translation_plugin_does_not_change_the_address_of_a_link() {
		$this->add_language_to_address();

		$link = $this->request_link();

		$this->assertIsArray( Link::verify( $this->agent, $link['req'], $link['sig'], $this->agent->keys()->fetch(), time() ) );
	}

	public function test_the_site_tests_the_address_the_vendor_calls() {
		$this->add_language_to_address();
		$this->agent->screen()->loopback_ok();

		$this->assertSame( AgentSite::HOME . '/?rest_route=' . AgentSite::ROUTE, end( AgentSite::$requests )['url'] );
	}

	public function test_a_site_that_visitors_open_over_https_uses_https() {
		$this->move_site_to( 'http://tl-customer.test', 'http://tl-customer.test' );

		$this->assertSame( AgentSite::HOME, $this->mint()['audience'] );
		$this->assertStringContainsString( 'name="tl_agent[enabled]"', $this->agent->screen()->grant_option_html() );
	}

	/**
	 * @dataProvider addresses_agents_cannot_reach
	 */
	public function test_the_customer_is_told_when_agents_cannot_reach_the_site( $home, $site_url, $reason ) {
		global $wpdb;

		$_SERVER['HTTPS'] = 0 === strpos( $home, 'https' ) ? 'on' : 'off';
		$this->move_site_to( $home, $site_url );
		$this->collect_deliveries();

		$link           = $this->request_link();
		$_GET['tl_req'] = $link['req'];
		$_GET['tl_sig'] = $link['sig'];
		$box            = $this->agent->screen()->grant_option_html();
		$panel          = $this->agent->screen()->request_panel_html();
		$_GET           = array();

		foreach ( array( $box, $panel ) as $html ) {
			$this->assertStringContainsString( 'Agent access is not available on this site.', $html );
			$this->assertStringContainsString( $reason, $html );
			$this->assertStringNotContainsString( '<input', $html );
		}

		$this->assertSame( 'site_address', $this->grant_from_link()->get_error_code() );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->agent->storage()->table( 'grants' )}" ) );
	}

	public function test_support_access_works_without_the_agent_when_agents_cannot_reach_the_site() {
		global $wpdb;

		// The customer ticks the box, then WordPress moves to another host.
		$this->move_site_to( 'https://tl-customer.test', 'https://fr.tl-customer.test' );

		$this->assertIsArray( $this->grant_support_access( array( 'tl-environment' ) ) );
		$this->assertStringContainsString( 'grant access from there', $this->agent->screen()->top_html( array(), '' ) );
		$this->assertArrayNotHasKey( 'tl_agent', end( AgentSite::$envelopes )['metaData'] );
		$this->assertSame( '0', $wpdb->get_var( "SELECT COUNT(*) FROM {$this->agent->storage()->table( 'grants' )}" ) );
	}

	public function addresses_agents_cannot_reach() {
		return array(
			'HTTP'                                    => array( 'http://tl-customer.test', 'http://tl-customer.test', 'starts with https://' ),
			'another host for WordPress'              => array( 'https://tl-customer.test', 'https://fr.tl-customer.test', 'https://tl-customer.test and https://fr.tl-customer.test' ),
			'an underscore in the host'               => array( 'https://my_site.test', 'https://my_site.test', 'https://my_site.test' ),
			'letters outside a to z in the host name' => array( 'https://münchen.test', 'https://münchen.test', 'https://münchen.test' ),
			'another port'                            => array( 'https://tl-customer.test:8443', 'https://tl-customer.test:8443', 'port 443 or 8080' ),
			'port 80'                                 => array( 'https://tl-customer.test:80', 'https://tl-customer.test:80', 'port 443 or 8080' ),
			'a dot at the end of the host'            => array( 'https://tl-customer.test.', 'https://tl-customer.test.', 'https://tl-customer.test.' ),
			'a host that ends in a number'            => array( 'https://shop.123', 'https://shop.123', 'https://shop.123' ),
			'a host that ends in a hex number'        => array( 'https://shop.0x7f', 'https://shop.0x7f', 'https://shop.0x7f' ),
			'an IP address written as one number'     => array( 'https://3221225985', 'https://3221225985', 'https://3221225985' ),
		);
	}

	/**
	 * @dataProvider addresses_agents_reach
	 */
	public function test_agents_can_reach_these_addresses( $home ) {
		$this->move_site_to( $home, $home );

		$this->assertSame( '', $this->agent->address_problem() );
	}

	public function addresses_agents_reach() {
		return array(
			'port 8080'             => array( 'https://tl-customer.test:8080' ),
			'port 443'              => array( 'https://tl-customer.test:443' ),
			'an IP address'         => array( 'https://192.0.2.7' ),
			'an IPv6 address'       => array( 'https://[2001:db8::7]' ),
			'a number in the name'  => array( 'https://shop24.test' ),
			'a number at the front' => array( 'https://123.test' ),
		);
	}

	public function test_wordpress_in_its_own_folder_is_no_problem() {
		$this->move_site_to( 'https://tl-customer.test', 'https://tl-customer.test/wp' );

		$this->assertSame( '', $this->agent->address_problem() );
		$this->assert_answered( $this->call( $this->mint() ) );
	}
}
