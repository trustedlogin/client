<?php
/**
 * Where the agent goes after a support login fails.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class EndpointFailedLoginPagesTest extends WP_UnitTestCase {

	private const NS = 'failed-login-pages';

	private const VENDOR_URL = 'https://vendor.example.test/';

	/** @var Endpoint */
	private $endpoint;

	/** @var string|null */
	private $redirected_to;

	public function setUp(): void {
		parent::setUp();

		$config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array( 'api_key' => '0123456789abcdef' ),
				'decay'  => WEEK_IN_SECONDS,
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => 'Failed Login Vendor',
					'email'       => 'support@vendor.example.test',
					'website'     => self::VENDOR_URL,
					'support_url' => self::VENDOR_URL . 'support/',
				),
			)
		);

		$this->endpoint      = new Endpoint( $config, new Logging( $config ) );
		$this->redirected_to = null;

		add_filter( 'wp_redirect', array( $this, 'capture_redirect' ), PHP_INT_MAX );
	}

	public function tearDown(): void {
		remove_filter( 'wp_redirect', array( $this, 'capture_redirect' ), PHP_INT_MAX );

		parent::tearDown();
	}

	/**
	 * Records the Location and returns false, so wp_redirect() sends no header.
	 *
	 * @param string $location Redirect target.
	 *
	 * @return false
	 */
	public function capture_redirect( $location ) {
		$this->redirected_to = $location;

		return false;
	}

	private function call_private( string $method, array $args = array() ) {
		$ref = new \ReflectionMethod( Endpoint::class, $method );
		$ref->setAccessible( true );

		return $ref->invokeArgs( $this->endpoint, $args );
	}

	/**
	 * wp_safe_redirect() alone swaps a vendor URL on another host for admin_url(),
	 * which sends a logged-out agent to the customer's login form.
	 */
	public function test_failed_login_returns_the_agent_to_the_vendor_site() {
		$trusted = $this->call_private( 'resolve_safe_referer', array( self::VENDOR_URL . 'wp-admin/admin.php?page=tl-access-key' ) );

		$this->assertSame( self::VENDOR_URL, $trusted, 'fixture: the vendor website must be a trusted return address' );
		$this->assertNotSame(
			wp_parse_url( home_url(), PHP_URL_HOST ),
			wp_parse_url( self::VENDOR_URL, PHP_URL_HOST ),
			'fixture: the vendor must be on another host than the customer site'
		);

		$url = add_query_arg( 'tl_attempt', 'lpat_00000000-0000-4000-8000-000000000000', $trusted );

		$this->call_private( 'redirect_to_trusted_url', array( $url ) );

		$this->assertSame( $url, $this->redirected_to );
	}

	/**
	 * The vendor's host is allowed for that one redirect only.
	 */
	public function test_vendor_host_is_not_left_in_allowed_redirect_hosts() {
		$this->call_private( 'redirect_to_trusted_url', array( self::VENDOR_URL . '?tl_attempt=lpat_x' ) );

		$this->assertSame( 'FALLBACK', wp_validate_redirect( self::VENDOR_URL, 'FALLBACK' ) );
	}
}
