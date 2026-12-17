<?php
/**
 * Integration tests for WordPress versions older than Client::MINIMUM_WP_VERSION.
 *
 * On those versions nothing can be granted, extended or used, and access can still be removed.
 * These tests set the version the SDK has read. tests/compat/ runs the SDK on real old versions.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class WordPressVersionTest extends WP_UnitTestCase {

	const NS = 'version-vendor';

	/** @var Config */
	private $config;

	/** @var Client */
	private $client;

	public function setUp(): void {
		parent::setUp();

		$this->config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array( 'api_key' => '0123456789abcdef' ),
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => 'Version & Vendor',
					'email'       => 'support@version.example.test',
					'website'     => 'https://version.example.test',
					'support_url' => 'https://version.example.test/support/',
				),
			)
		);

		add_filter( 'pre_http_request', array( $this, 'refuse_http' ) );
		add_filter( 'trustedlogin/' . self::NS . '/meets_ssl_requirement', '__return_true' );

		$this->client = new Client( $this->config, false );

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin_id );
		wp_set_current_user( $admin_id );
	}

	public function tearDown(): void {
		$this->set_wp_version( null );

		parent::tearDown();
	}

	public function refuse_http() {
		return new \WP_Error( 'no_network', 'No network in tests.' );
	}

	private function set_wp_version( $version ) {
		$property = new \ReflectionProperty( Utils::class, 'wp_version' );
		$property->setAccessible( true );
		$property->setValue( null, $version );
	}

	private function get_private( $instance, $name ) {
		$property = new \ReflectionProperty( $instance, $name );
		$property->setAccessible( true );

		return $property->getValue( $instance );
	}

	private function form() {
		$logging = new Logging( $this->config );

		return new Form( $this->config, $logging, new SupportUser( $this->config, $logging ), new SiteAccess( $this->config, $logging ) );
	}

	private function create_support_user( $expires ) {
		$user_id = self::factory()->user->create( array( 'role' => 'editor', 'user_registered' => '2020-01-01 00:00:00' ) );

		update_user_option( $user_id, 'tl_' . self::NS . '_id', str_repeat( 'a', 32 ), true );
		update_user_option( $user_id, 'tl_' . self::NS . '_site_hash', str_repeat( 'b', 64 ), true );
		update_user_option( $user_id, 'tl_' . self::NS . '_expires', $expires );

		return $user_id;
	}

	private function auth_screen() {
		$method = new \ReflectionMethod( Form::class, 'render_auth_screen' );
		$method->setAccessible( true );

		return (string) $method->invoke( $this->form() );
	}

	/**
	 * @dataProvider data_versions
	 */
	public function test_is_wp_supported( $version, $expected ) {
		$this->set_wp_version( $version );

		$this->assertSame( $expected, Client::is_wp_supported() );
	}

	public function data_versions() {
		return array(
			'oldest version with removal' => array( '4.1', false ),
			'last unsupported version'    => array( '4.4.33', false ),
			'minimum'                     => array( '4.5', true ),
			'two-digit version'           => array( '10.0', true ),
			'development version'         => array( '7.3-alpha-61234-src', true ),
		);
	}

	public function test_version_comes_from_wordpress_when_a_plugin_overwrites_the_global() {
		$real_version          = $GLOBALS['wp_version'];
		$GLOBALS['wp_version'] = '1.0';

		try {
			$version      = Utils::get_wp_version();
			$is_supported = Client::is_wp_supported();
		} finally {
			$GLOBALS['wp_version'] = $real_version;
		}

		$this->assertSame( $real_version, $version );
		$this->assertTrue( $is_supported );
	}

	public function test_grant_is_refused_and_creates_no_user() {
		$this->set_wp_version( '4.4' );

		$result = $this->client->grant_access();

		$this->assertWPError( $result );
		$this->assertSame( 'unsupported_wordpress', $result->get_error_code() );
		$this->assertStringContainsString( 'update WordPress to version 4.5', $result->get_error_message() );
		$this->assertSame( array(), ( new SupportUser( $this->config, new Logging( $this->config ) ) )->get_all() );
	}

	public function test_extending_is_refused_and_keeps_the_expiration() {
		$expires = time() + HOUR_IN_SECONDS;
		$user_id = $this->create_support_user( $expires );
		$this->set_wp_version( '4.4' );

		$result = $this->client->grant_access();

		$this->assertWPError( $result );
		$this->assertSame( 'unsupported_wordpress', $result->get_error_code() );
		$this->assertSame( $expires, (int) get_user_option( 'tl_' . self::NS . '_expires', $user_id ) );
	}

	public function test_button_is_empty() {
		$form = $this->form();

		$this->assertStringContainsString( 'button-trustedlogin-' . self::NS, $form->generate_button( array(), false ) );

		$this->set_wp_version( '4.4' );

		$this->assertSame( '', $form->generate_button( array(), false ) );
	}

	public function test_screen_asks_for_an_update_instead_of_showing_the_grant_button() {
		$this->set_wp_version( '4.4' );

		$html = $this->auth_screen();

		$this->assertStringContainsString( 'To give Version &amp; Vendor support access to this site, update WordPress to version 4.5 or newer.', $html );
		$this->assertStringContainsString( 'auth__contact', $html );
		$this->assertStringNotContainsString( 'tl-client-grant-button', $html );
		$this->assertStringNotContainsString( 'Try reconnecting', $html );
	}

	public function test_screen_keeps_the_revoke_button_for_existing_access() {
		$this->create_support_user( time() + HOUR_IN_SECONDS );
		$this->set_wp_version( '4.4' );

		$html = $this->auth_screen();

		$this->assertStringContainsString( 'update WordPress to version 4.5', $html );
		$this->assertStringContainsString( Endpoint::REVOKE_SUPPORT_QUERY_PARAM . '=', $html );
		$this->assertStringNotContainsString( 'tl-client-grant-button', $html );
	}

	public function test_endpoint_keeps_the_revoke_handler_and_drops_the_login_handler() {
		$endpoint = new Endpoint( $this->config, new Logging( $this->config ) );
		$this->set_wp_version( '4.4' );

		$endpoint->init();

		$this->assertSame( 100, has_action( 'init', array( $endpoint, 'maybe_revoke_support' ) ) );
		$this->assertSame( 100, has_action( 'admin_init', array( $endpoint, 'maybe_revoke_support' ) ) );
		$this->assertFalse( has_action( 'template_redirect', array( $endpoint, 'maybe_login_support' ) ) );

		$this->set_wp_version( '4.5' );
		$endpoint->init();

		$this->assertSame( 99, has_action( 'template_redirect', array( $endpoint, 'maybe_login_support' ) ) );
	}

	public function test_expired_access_is_still_removed() {
		$user_id = $this->create_support_user( time() - HOUR_IN_SECONDS );
		$this->set_wp_version( '4.1' );

		( new Cron( $this->config, new Logging( $this->config ) ) )->reconcile();

		$this->assertFalse( get_user_by( 'id', $user_id ) );
	}

	public function test_uninstall_still_removes_access() {
		$user_id = $this->create_support_user( time() + HOUR_IN_SECONDS );
		$this->set_wp_version( '4.1' );

		Client::uninstall( $this->config );

		$this->assertFalse( get_user_by( 'id', $user_id ) );
	}
}
