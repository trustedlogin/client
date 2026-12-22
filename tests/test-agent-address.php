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
}
