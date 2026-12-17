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

class TrustedLoginFormLoginScreenRedirectTest extends WP_UnitTestCase {

	const NS = 'loginredirect-vendor';

	const HIDDEN_SLUG = 'hidden-login';

	const VENDOR_ORIGIN = 'https://loginredirect.example.test';

	const ORIGIN_QUERY = '&origin=https%3A%2F%2Floginredirect.example.test';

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

		// WP_UnitTestCase restores every hook and $wp_actions after each test.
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
				'website'     => self::VENDOR_ORIGIN,
				'support_url' => self::VENDOR_ORIGIN . '/support/',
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
				return home_url( '/' . TrustedLoginFormLoginScreenRedirectTest::HIDDEN_SLUG . '/' );
			}
		);
	}

	private function grant_request( $extra = array() ) {
		$_GET = array_merge(
			array(
				'action' => 'trustedlogin',
				'ns'     => self::NS,
				'origin' => self::VENDOR_ORIGIN,
			),
			$extra
		);
	}

	/**
	 * The redirect URL for a grant request from the vendor's website to the hidden login page.
	 *
	 * @param string $extra_query Query added after the origin, starting with "&".
	 * @param string $base        Scheme, host and port. Defaults to home_url()'s.
	 */
	private function expected_url( $extra_query = '', $base = null ) {
		$base = ( null === $base ) ? $this->origin : $base;

		return $base . '/hidden-login/?action=trustedlogin&ns=' . self::NS . self::ORIGIN_QUERY . $extra_query . '&tl_login_redirect=1';
	}

	/**
	 * Runs $fn and returns the redirect it sends, as "status location", or '' when there is none.
	 */
	private function capture_redirect( callable $fn ) {
		add_filter(
			'wp_redirect',
			function ( $location, $status ) {
				throw new \RuntimeException( $status . ' ' . $location );
			},
			10,
			2
		);

		try {
			$fn();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}

		return '';
	}

	public function test_logged_in_admin_is_sent_to_the_hidden_login_page() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		$this->assertSame(
			$this->expected_url(),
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
				'origin'             => 'https://loginredirect.example.test/a b?x=1&y=2#frag',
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
			. '&origin=' . rawurlencode( 'https://loginredirect.example.test/a b?x=1&y=2#frag' )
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
			$this->expected_url(),
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_request_host_is_kept() {
		$this->login_as_admin();
		add_filter(
			'login_url',
			function () {
				return 'https://example.org/' . TrustedLoginFormLoginScreenRedirectTest::HIDDEN_SLUG . '/';
			}
		);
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
			$this->expected_url( '', 'https://www.example.org:8443' ),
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
				return home_url( '/?' . TrustedLoginFormLoginScreenRedirectTest::HIDDEN_SLUG );
			}
		);
		$this->grant_request();

		$this->assertSame(
			$this->origin . '/?hidden-login&action=trustedlogin&ns=' . self::NS . self::ORIGIN_QUERY . '&tl_login_redirect=1',
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_no_redirect_on_a_site_with_the_default_login_page() {
		$this->login_as_admin();
		$this->grant_request();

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
		$this->grant_request( array( 'revoked' => '1' ) );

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

		$redirect = $this->capture_redirect( array( $this->form, 'maybe_redirect_to_login_screen' ) );

		$this->assertSame(
			'302 ' . $this->expected_url(),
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

	public function test_redirect_is_hooked_to_init_and_hidden_login_plugins() {
		global $wp_filter;

		new Client( new Config( $this->minimal_config() ) );

		$expected = array(
			'init'                           => 'maybe_redirect_to_login_screen',
			'wps_hide_login_before_redirect' => 'maybe_redirect_to_login_screen',
			'aios_before_set_404'            => 'maybe_redirect_blocked_login_request',
		);

		foreach ( $expected as $hook => $method ) {
			$found = false;
			if ( isset( $wp_filter[ $hook ] ) ) {
				foreach ( $wp_filter[ $hook ]->callbacks as $callbacks ) {
					foreach ( $callbacks as $callback ) {
						if ( is_array( $callback['function'] )
							&& $callback['function'][0] instanceof Form
							&& $method === $callback['function'][1] ) {
							$found = true;
						}
					}
				}
			}
			$this->assertTrue( $found, $method . ' is hooked to ' . $hook );
		}
	}

	public function test_origin_matching_the_vendor_website_is_redirected_ignoring_case_and_www() {
		$this->login_as_admin();
		$this->hide_login_page();

		foreach ( array( 'https://LoginRedirect.Example.Test', 'https://www.loginredirect.example.test/support/', 'http://loginredirect.example.test:80', 'https://loginredirect.example.test:443' ) as $origin ) {
			$this->grant_request( array( 'origin' => $origin ) );

			$this->assertSame(
				$this->origin . '/hidden-login/?action=trustedlogin&ns=' . self::NS . '&origin=' . rawurlencode( $origin ) . '&tl_login_redirect=1',
				$this->form->get_login_screen_redirect_url(),
				$origin
			);
		}
	}

	public function test_www_on_the_vendor_website_matches_an_origin_without_it() {
		$config                       = $this->minimal_config();
		$config['vendor']['website']  = 'https://www.loginredirect.example.test/';
		$form                         = $this->build_form_for( new Client( new Config( $config ), false ) );

		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		$this->assertSame(
			$this->expected_url(),
			$form->get_login_screen_redirect_url()
		);
	}

	public function test_no_redirect_when_origin_is_not_the_vendor_website() {
		$this->login_as_admin();
		$this->hide_login_page();

		$origins = array(
			'https://evil.example.test',
			'https://loginredirect.example.test.evil.test',
			'https://evil-loginredirect.example.test',
			'https://sub.loginredirect.example.test',
			'https://loginredirect.example.test:8443',
			'https://loginredirect.example.test@evil.example.test',
			'https://evil.example.test\\@loginredirect.example.test',
			'https://evil.example.test#@loginredirect.example.test',
			"https://loginredirect.example.test\n.evil.test",
			'//loginredirect.example.test',
			'loginredirect.example.test',
			'ftp://loginredirect.example.test',
			'javascript://loginredirect.example.test/%0Aalert(1)',
			'not a url',
			'',
		);

		foreach ( $origins as $origin ) {
			$this->grant_request( array( 'origin' => $origin ) );

			$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'origin: ' . $origin );
		}
	}

	public function test_no_redirect_without_an_origin() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();
		unset( $_GET['origin'] );

		$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'missing' );

		$this->grant_request( array( 'origin' => array( self::VENDOR_ORIGIN ) ) );

		$this->assertSame( '', $this->form->get_login_screen_redirect_url(), 'array' );
	}

	public function test_debug_param_is_forwarded() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request( array( 'debug' => '1' ) );

		$this->assertSame(
			$this->expected_url( '&debug=1' ),
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_scheme_comes_from_the_login_url() {
		$this->login_as_admin();
		add_filter(
			'login_url',
			function () {
				return set_url_scheme( home_url( '/' . TrustedLoginFormLoginScreenRedirectTest::HIDDEN_SLUG . '/' ), 'https' );
			}
		);
		$this->grant_request();
		unset( $_SERVER['HTTPS'] );

		$this->assertSame(
			$this->expected_url( '', str_replace( 'http://', 'https://', $this->origin ) ),
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_scheme_falls_back_to_the_request_when_the_login_url_has_none() {
		$this->login_as_admin();
		add_filter(
			'login_url',
			function () {
				return '/' . TrustedLoginFormLoginScreenRedirectTest::HIDDEN_SLUG . '/';
			}
		);
		$this->grant_request();
		$_SERVER['HTTPS'] = 'on';

		$this->assertSame(
			$this->expected_url( '', str_replace( 'http://', 'https://', $this->origin ) ),
			$this->form->get_login_screen_redirect_url()
		);
	}

	public function test_filter_can_turn_the_redirect_off() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		$filter = 'trustedlogin/' . self::NS . '/login_screen/redirect_url';

		foreach ( array( '', false, null, array( 'x' ) ) as $value ) {
			remove_all_filters( $filter );
			add_filter(
				$filter,
				function () use ( $value ) {
					return $value;
				}
			);

			$this->assertSame( '', $this->form->get_login_screen_redirect_url(), var_export( $value, true ) );
		}
	}

	public function test_filter_receives_the_url_and_can_change_it_on_the_same_site() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		$received = null;
		add_filter(
			'trustedlogin/' . self::NS . '/login_screen/redirect_url',
			function ( $url ) use ( &$received ) {
				$received = $url;
				return $url . '&custom=1';
			}
		);

		$this->assertSame(
			$this->expected_url() . '&custom=1',
			$this->form->get_login_screen_redirect_url()
		);
		$this->assertSame(
			$this->expected_url(),
			$received
		);
	}

	public function test_filter_cannot_send_the_admin_to_another_site() {
		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();

		add_filter(
			'trustedlogin/' . self::NS . '/login_screen/redirect_url',
			function () {
				return 'https://evil.example.test/hidden-login/';
			}
		);

		$this->assertSame( '', $this->form->get_login_screen_redirect_url() );
	}

	/**
	 * All In One WP Security answers wp-login.php with a 404 from its wp_loaded handler. By then it has added its
	 * site_url filter, and $pagenow is still wp-login.php because the request ran wp-login.php itself.
	 */
	public function test_redirect_runs_when_all_in_one_wp_security_blocks_the_login_page() {
		global $pagenow;

		new Client( new Config( $this->minimal_config() ) );

		$this->login_as_admin();
		$this->hide_login_page();
		$this->grant_request();
		$pagenow = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$redirect = $this->capture_redirect(
			function () {
				do_action( 'aios_before_set_404' );
			}
		);

		$this->assertSame(
			'302 ' . $this->expected_url(),
			$redirect
		);
	}

	public function test_all_in_one_wp_security_404_is_kept_for_a_foreign_origin_or_logged_out_visitor() {
		global $pagenow;

		$this->hide_login_page();
		$pagenow = 'wp-login.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->grant_request();
		$this->assertSame( '', $this->form->get_login_screen_redirect_url( true ), 'logged out' );

		$this->login_as_admin();
		$this->grant_request( array( 'origin' => 'https://evil.example.test' ) );
		$this->assertSame( '', $this->form->get_login_screen_redirect_url( true ), 'foreign origin' );
	}

	public function test_logged_out_redirect_to_keeps_wordpress_subfolder_once() {
		global $wp_actions;

		$this->set_siteurl( 'http://example.org/wp' );

		$_SERVER['REQUEST_URI'] = '/wp/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test&redirect_to=https%3A%2F%2Fevil.example.test';
		$this->grant_request(
			array(
				'origin'      => 'https://vendor.example.test',
				'redirect_to' => 'https://evil.example.test',
			)
		);

		$wp_actions['login_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->form->maybe_print_request_screen();

		$this->assertSame(
			'http://example.org/wp/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			$_REQUEST['redirect_to']
		);
	}

	/**
	 * Runs maybe_print_request_screen() for a logged-out visitor and returns the redirect_to it sets.
	 *
	 * @param string      $request_uri Request path and query.
	 * @param string|null $siteurl     Value for the siteurl option, or null to keep it.
	 */
	private function logged_out_redirect_to( $request_uri, $siteurl = null ) {
		global $wp_actions;

		if ( null !== $siteurl ) {
			$this->set_siteurl( $siteurl );
		}

		$_SERVER['REQUEST_URI'] = $request_uri;
		parse_str( (string) wp_parse_url( $request_uri, PHP_URL_QUERY ), $request_args );
		$this->grant_request(
			array_merge(
				$request_args,
				array(
					'origin'      => 'https://vendor.example.test',
					'redirect_to' => 'https://evil.example.test',
				)
			)
		);

		unset( $_REQUEST['redirect_to'] );
		$wp_actions['login_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->form->maybe_print_request_screen();

		return $_REQUEST['redirect_to'];
	}

	/**
	 * Sets siteurl through a filter, which also works when the test environment defines WP_SITEURL.
	 */
	private function set_siteurl( $siteurl ) {
		add_filter(
			'pre_option_siteurl',
			function () use ( $siteurl ) {
				return $siteurl;
			},
			20
		);
	}

	private function logged_out_grant_query() {
		return '?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test';
	}

	public function test_logged_out_redirect_to_keeps_the_login_page_of_a_root_install() {
		$redirect_to = $this->logged_out_redirect_to(
			'/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test&redirect_to=https%3A%2F%2Fevil.example.test'
		);

		$this->assertSame(
			untrailingslashit( site_url() ) . '/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_keeps_the_blog_subfolder_once() {
		$redirect_to = $this->logged_out_redirect_to(
			'/blog/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			'http://example.org/blog'
		);

		$this->assertSame(
			'http://example.org/blog/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_keeps_the_wordpress_folder_once_when_home_is_the_site_root() {
		add_filter(
			'pre_option_home',
			function () {
				return 'http://example.org';
			},
			20
		);

		$redirect_to = $this->logged_out_redirect_to(
			'/wp/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			'http://example.org/wp'
		);

		$this->assertSame(
			'http://example.org/wp/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_ignores_a_login_url_filter_that_points_to_a_front_end_page() {
		add_filter(
			'login_url',
			function () {
				return home_url( '/member-login/' );
			}
		);

		$redirect_to = $this->logged_out_redirect_to(
			'/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test'
		);

		$this->assertSame(
			untrailingslashit( site_url() ) . '/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
		$this->assertStringNotContainsString( 'member-login', $redirect_to );
	}

	public function test_logged_out_redirect_to_stays_on_a_renamed_login_slug() {
		$this->hide_login_page();

		$redirect_to = $this->logged_out_redirect_to(
			'/secret-login/?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test'
		);

		$this->assertSame(
			untrailingslashit( site_url() ) . '/secret-login/' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_restores_the_folder_a_proxy_removed() {
		$redirect_to = $this->logged_out_redirect_to(
			'/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			'http://example.org/blog'
		);

		$this->assertSame(
			'http://example.org/blog/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_treats_a_sibling_folder_as_outside_the_site_path() {
		$redirect_to = $this->logged_out_redirect_to(
			'/blogger/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			'http://example.org/blog'
		);

		$this->assertSame(
			'http://example.org/blog/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_keeps_a_renamed_slug_outside_the_site_path() {
		$redirect_to = $this->logged_out_redirect_to(
			'/secret-login/?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test',
			'http://example.org/blog'
		);

		$this->assertSame(
			'http://example.org/secret-login/' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_uses_the_site_login_page_for_a_request_that_names_another_host() {
		$redirect_to = $this->logged_out_redirect_to(
			'//evil.example.test/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test'
		);

		$this->assertSame(
			untrailingslashit( site_url() ) . '/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}

	public function test_logged_out_redirect_to_uses_the_site_login_page_without_a_request_uri() {
		$this->grant_request( array( 'origin' => 'https://vendor.example.test' ) );
		unset( $_SERVER['REQUEST_URI'], $_REQUEST['redirect_to'] );

		global $wp_actions;
		$wp_actions['login_init'] = 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited

		$this->form->maybe_print_request_screen();

		$this->assertSame(
			untrailingslashit( site_url() ) . '/wp-login.php' . $this->logged_out_grant_query(),
			$_REQUEST['redirect_to']
		);
	}

	/**
	 * @dataProvider sites_with_a_login_page_found_by_a_parameter
	 */
	public function test_logged_out_redirect_to_keeps_the_parameter_that_finds_the_login_page( $login_url, $request_uri, $expected ) {
		add_filter(
			'login_url',
			function () use ( $login_url ) {
				return $login_url;
			}
		);

		$query = '&action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test';

		$this->assertSame( $expected . $query, $this->logged_out_redirect_to( $request_uri, 'http://example.org' ) );
	}

	public function sites_with_a_login_page_found_by_a_parameter() {
		return array(
			'without a value' => array( 'http://example.org/?hidden-login', '/?hidden-login&action=trustedlogin', 'http://example.org/?hidden-login' ),
			'with a value'    => array( 'http://example.org/?page=sign%20in', '/?page=sign%20in&action=trustedlogin', 'http://example.org/?page=sign%20in' ),
		);
	}

	public function test_logged_out_redirect_to_ignores_login_url_parameters_that_the_request_does_not_have() {
		add_filter(
			'login_url',
			function () {
				return 'http://example.org/?hidden-login&redirect_to=https%3A%2F%2Fexample.org%2F&list[]=1';
			}
		);

		$this->assertSame(
			'http://example.org/wp-login.php' . $this->logged_out_grant_query(),
			$this->logged_out_redirect_to( '/wp-login.php?hidden-login=other&list[]=1', 'http://example.org' )
		);
	}

	public function test_logged_out_redirect_to_keeps_only_the_grant_screen_args() {
		$redirect_to = $this->logged_out_redirect_to(
			'/wp-login.php?action=trustedlogin&ns=' . self::NS . '&origin=https%3A%2F%2Fvendor.example.test&unrelated=x&redirect_to=https%3A%2F%2Fevil.example.test'
		);

		$this->assertSame(
			untrailingslashit( site_url() ) . '/wp-login.php' . $this->logged_out_grant_query(),
			$redirect_to
		);
	}
}
