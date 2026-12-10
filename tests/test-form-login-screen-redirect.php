<?php
/**
 * Integration tests for the grant-screen redirect on sites that move the
 * login page (WPS Hide Login and similar plugins), and for the
 * redirect_to value set for logged-out visitors of the grant screen.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class FormLoginScreenRedirectTest extends WP_UnitTestCase {

	const NS = 'loginredirect-vendor';

	const HIDDEN_SLUG = 'hidden-login';

	/** @var Client */
	private $client;

	/** @var Form */
	private $form;

	/** @var array */
	private $saved_server;

	/** @var array */
	private $saved_get;

	/** @var array */
	private $saved_request;

	/** @var string */
	private $saved_pagenow;

	/** @var string Scheme, host and port of home_url(), e.g. http://localhost:8889 */
	private $origin;

	public function setUp(): void {
		parent::setUp();

		global $pagenow;

		$this->saved_server  = $_SERVER;
		$this->saved_get     = $_GET;
		$this->saved_request = $_REQUEST;
		$this->saved_pagenow = $pagenow;

		$home         = wp_parse_url( home_url() );
		$host         = $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		$this->origin = 'http://' . $host;

		$_SERVER['HTTP_HOST']      = $host;
		$_SERVER['REQUEST_METHOD'] = 'GET';
		unset( $_SERVER['HTTPS'] );

		// A hidden-login plugin redirects /wp-login.php to the front end
		// and sets $pagenow to index.php for that request.
		$pagenow = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->client = new Client( new Config( $this->minimal_config() ), false );
		$this->form   = $this->build_form_for( $this->client );
	}

	public function tearDown(): void {
		global $pagenow;

		$_SERVER  = $this->saved_server;
		$_GET     = $this->saved_get;
		$_REQUEST = $this->saved_request;
		$pagenow  = $this->saved_pagenow; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		remove_all_filters( 'login_url' );
		remove_all_filters( 'allowed_redirect_hosts' );
		remove_all_filters( 'wp_doing_ajax' );
		remove_all_filters( 'wp_doing_cron' );
		remove_all_filters( 'wp_redirect' );

		parent::tearDown();
	}

	private function build_form_for( Client $client ) {
		$ref = new \ReflectionClass( '\TrustedLogin\Client' );

		return new Form(
			$this->reflect_get( $ref, $client, 'config' ),
			$this->reflect_get( $ref, $client, 'logging' ),
			$this->reflect_get( $ref, $client, 'support_user' ),
			$this->reflect_get( $ref, $client, 'site_access' )
		);
	}

	private function reflect_get( \ReflectionClass $ref, $instance, $name ) {
		$prop = $ref->getProperty( $name );
		$prop->setAccessible( true );

		return $prop->getValue( $instance );
	}

	private function minimal_config() {
		return array(
			'role'   => 'editor',
			'auth'   => array(
				'api_key' => '0123456789abcdef',
			),
			'decay'  => WEEK_IN_SECONDS,
			'vendor' => array(
				'namespace'   => self::NS,
				'title'       => 'Login Redirect Vendor',
				'email'       => 'support@loginredirect.example.test',
				'website'     => 'https://loginredirect.example.test',
				'support_url' => 'https://loginredirect.example.test/support/',
			),
		);
	}

	private function login_as_admin() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}
		wp_set_current_user( $admin_id );
	}

	private function hide_login_page() {
		add_filter(
			'login_url',
			function () {
				return home_url( '/' . FormLoginScreenRedirectTest::HIDDEN_SLUG . '/' );
			}
		);
	}

	private function grant_request( $extra = array() ) {
		$_GET = array_merge(
			array(
				'action' => 'trustedlogin',
				'ns'     => self::NS,
			),
			$extra
		);
	}

	public function test_logged_in_admin_is_sent_to_the_hidden_login_page() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request( array( 'origin' => 'https://vendor.example.test' ) );

		$this->assertSame(
			$this->origin . '/hidden-login/?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test&tl_login_redirect=1',
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_only_allowed_params_are_forwarded_and_each_is_encoded() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request(
			array(
				'redirect_to'        => 'https://evil.example.test/',
				'interim-login'      => '1',
				'reauth'             => '1',
				'unrelated'          => 'x',
				'origin'             => 'https://vendor.example.test/a b?x=1&y=2#frag',
				'revoking'           => '1',
				'revoked'            => '1',
				'reference_id'       => 'ref <1>&"2"',
				'ref'                => 'abc',
				'tl-preflight-retry' => self::NS,
				'_wpnonce'           => 'n0nce',
			)
		);

		$url = $this->form->get_login_screen_redirect_url();

		$this->assertSame(
			$this->origin . '/hidden-login/?action=trustedlogin'
			. '&ns=' . self::NS
			. '&origin=' . rawurlencode( 'https://vendor.example.test/a b?x=1&y=2#frag' )
			. '&revoking=1'
			. '&revoked=1'
			. '&reference_id=' . rawurlencode( 'ref <1>&"2"' )
			. '&ref=abc'
			. '&tl-preflight-retry=' . self::NS
			. '&_wpnonce=n0nce'
			. '&tl_login_redirect=1',
			$url
		);

		$this->assertStringNotContainsString( 'redirect_to', $url );
		$this->assertStringNotContainsString( 'interim-login', $url );
		$this->assertStringNotContainsString( 'reauth', $url );
		$this->assertStringNotContainsString( 'unrelated', $url );
	}

	public function test_array_values_are_not_forwarded() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request( array( 'ref' => array( 'a', 'b' ) ) );

		$this->assertSame(
			$this->origin . '/hidden-login/?action=trustedlogin&ns=' . self::NS . '&tl_login_redirect=1',
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_request_scheme_and_host_are_kept() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		$_SERVER['HTTPS']     = 'on';
		$_SERVER['HTTP_HOST'] = 'www.example.org:8443';

		add_filter(
			'allowed_redirect_hosts',
			function ( $hosts ) {
				$hosts[] = 'www.example.org';
				return $hosts;
			}
		);

		$this->assertSame(
			'https://www.example.org:8443/hidden-login/?action=trustedlogin&ns=' . self::NS . '&tl_login_redirect=1',
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_no_redirect_when_request_host_is_not_an_allowed_redirect_host() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		$_SERVER['HTTP_HOST'] = 'other-host.example.test';

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_login_url_query_is_kept_when_permalinks_are_plain() {
		$this->login_as_admin();
		add_filter(
			'login_url',
			function () {
				return home_url( '/?' . FormLoginScreenRedirectTest::HIDDEN_SLUG );
			}
		);
		$this->grant_request();

		$this->assertSame(
			$this->origin . '/?hidden-login&action=trustedlogin&ns=' . self::NS . '&tl_login_redirect=1',
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_no_redirect_on_a_site_with_the_default_login_page() {
		$this->login_as_admin();
		$this->grant_request( array( 'origin' => 'https://vendor.example.test' ) );

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_no_redirect_when_already_on_a_login_page() {
		global $pagenow;

		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		// Set for the real wp-login.php and for the hidden login slug.
		$pagenow = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_no_second_redirect_when_marker_is_present() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request( array( 'tl_login_redirect' => '1' ) );

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_revoke_return_does_not_redirect_on_hidden_slug_or_plain_site() {
		global $pagenow;

		$this->login_as_admin();
		$this->grant_request(
			array(
				'revoked' => '1',
				'origin'  => 'https://vendor.example.test',
			)
		);

		$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'plain site' );

		$this->hide_login_page();
		$pagenow = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'hidden login slug' );
	}

	public function test_logged_out_visitor_is_not_redirected() {
		$this->hide_login_page();
		$this->grant_request();

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_user_without_create_users_is_not_redirected() {
		$editor_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor_id );
		$this->hide_login_page();
		$this->grant_request();

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_other_namespace_is_not_redirected() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request( array( 'ns' => 'some-other-vendor' ) );

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_other_action_is_not_redirected() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request( array( 'action' => 'lostpassword' ) );

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_post_request_is_not_redirected() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();
		$_SERVER['REQUEST_METHOD'] = 'POST';

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	public function test_ajax_and_cron_requests_are_not_redirected() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'ajax' );
		remove_all_filters( 'wp_doing_ajax' );

		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'cron' );
	}

	/**
	 * nocache_headers() returns early once output has started, which is always the case under
	 * PHPUnit. The Cache-Control header is asserted in compat-wps-hide-login.spec.ts instead.
	 */
	public function test_redirect_is_a_302_to_the_login_screen() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		add_filter(
			'wp_redirect',
			function ( $location, $status ) {
				throw new \RuntimeException( $status . ' ' . $location );
			},
			10,
			2
		);

		$redirect = '';
		try {
			$this->form->maybe_redirect_to_login_screen();
		} catch ( \RuntimeException $e ) {
			$redirect = $e->getMessage();
		}

		$this->assertSame(
			'302 ' . $this->origin . '/hidden-login/?action=trustedlogin&ns=' . self::NS . '&tl_login_redirect=1',
			$redirect
		);
	}

	public function test_redirect_does_nothing_for_logged_out_visitor() {
		$this->hide_login_page();
		$this->grant_request();

		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new \RuntimeException( 'unexpected redirect to ' . $location );
			}
		);

		$this->assertNull( $this->form->maybe_redirect_to_login_screen() );
	}

	public function test_redirect_is_hooked_to_init_and_wps_hide_login() {
		global $wp_filter;

		new Client( new Config( $this->minimal_config() ) );

		foreach ( array( 'init', 'wps_hide_login_before_redirect' ) as $hook ) {
			$found = false;
			if ( isset( $wp_filter[ $hook ] ) ) {
				foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
					foreach ( $callbacks as $callback ) {
						if ( is_array( $callback['function'] )
							&& $callback['function'][0] instanceof Form
							&& 'maybe_redirect_to_login_screen' === $callback['function'][1] ) {
							$found = true;
							remove_action( $hook, $callback['function'], $priority );
						}
					}
				}
			}
			$this->assertTrue( $found, 'maybe_redirect_to_login_screen is hooked to ' . $hook );
		}

		foreach ( array_keys( $wp_filter ) as $hook ) {
			if ( 0 === strpos( $hook, 'trustedlogin/' . self::NS . '/' ) ) {
				remove_all_actions( $hook );
			}
		}
	}

	public function test_logged_out_redirect_to_keeps_wordpress_subfolder_once() {
		global $wp_actions;

		update_option( 'siteurl', 'http://example.org/wp' );

		$_SERVER['REQUEST_URI'] = '/wp/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test&redirect_to=https%3A%2F%2Fevil.example.test';
		$this->grant_request(
			array(
				'origin'      => 'https://vendor.example.test',
				'redirect_to' => 'https://evil.example.test',
			)
		);

		$saved_login_init          = isset( $wp_actions['login_init'] ) ? $wp_actions['login_init'] : null;
		$wp_actions['login_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		try {
			$this->form->maybe_print_request_screen();
		} finally {
			if ( null === $saved_login_init ) {
				unset( $wp_actions['login_init'] );
			} else {
				$wp_actions['login_init'] = $saved_login_init; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			}
		}

		$this->assertSame(
			'http://example.org/wp/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			$_REQUEST['redirect_to']
		);
	}
}
