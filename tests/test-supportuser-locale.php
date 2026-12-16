<?php
/**
 * The language a support agent sees in the customer's WordPress admin: the agent's own,
 * then the `support_user/locale` setting, then the site's.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class SupportUserLocaleTest extends WP_UnitTestCase {

	const NS = 'locale-vendor';

	const IDENTIFIER = 'a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4';

	/** @var string[] Locales the customer's site has language files for. */
	private $installed_locales = array();

	public function setUp(): void {
		parent::setUp();

		add_filter( 'send_auth_cookies', '__return_false' );
		add_filter( 'get_available_languages', array( $this, 'get_installed_locales' ) );
		add_filter( 'pre_http_request', array( $this, 'approve_agent' ) );
	}

	public function tearDown(): void {
		$_POST = array();

		parent::tearDown();
	}

	public function get_installed_locales() {
		return $this->installed_locales;
	}

	/**
	 * Stands in for the TrustedLogin API approving the agent's login.
	 */
	public function approve_agent() {
		return array(
			'response' => array(
				'code'    => 204,
				'message' => 'No Content',
			),
			'body'     => '',
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * @param mixed  $setting The `support_user/locale` setting, or null to leave the setting out.
	 * @param string $ns      Vendor namespace.
	 *
	 * @return Config
	 */
	private function config( $setting = null, $ns = self::NS ) {
		$settings = array(
			'role'   => 'editor',
			'auth'   => array(
				'api_key' => '0123456789abcdef',
			),
			'vendor' => array(
				'namespace'   => $ns,
				'title'       => $ns,
				'email'       => $ns . '+{hash}@example.test',
				'website'     => 'https://example.test',
				'support_url' => 'https://example.test/support/',
			),
		);

		if ( null !== $setting ) {
			$settings['support_user'] = array( 'locale' => $setting );
		}

		$config = new Config( $settings );
		$config->validate();

		return $config;
	}

	/**
	 * Returns the ID of the namespace's support user, creating one with active access if needed.
	 */
	private function grant_access( Config $config ) {
		$support_user = new SupportUser( $config, new Logging( $config ) );
		$existing     = $support_user->get( self::IDENTIFIER );

		if ( $existing ) {
			return $existing->ID;
		}

		$user_id = $support_user->create();

		$this->assertIsInt( $user_id );

		$cron = new Cron( $config, new Logging( $config ) );

		$this->assertSame(
			Encryption::hash( self::IDENTIFIER ),
			$support_user->setup( $user_id, self::IDENTIFIER, time() + DAY_IN_SECONDS, $cron )
		);

		return $user_id;
	}

	/**
	 * Logs an agent in and returns the support user's ID.
	 *
	 * @param mixed  $setting          The `support_user/locale` setting, or null to leave the setting out.
	 * @param mixed  $requested_locale The agent's locale, or an empty string when the vendor's site sends none.
	 * @param string $ns               Vendor namespace.
	 */
	private function log_in( $setting = null, $requested_locale = '', $ns = self::NS ) {
		$config       = $this->config( $setting, $ns );
		$support_user = new SupportUser( $config, new Logging( $config ) );
		$user_id      = $this->grant_access( $config );

		$this->assertTrue( $support_user->maybe_login( self::IDENTIFIER, $requested_locale ) );
		$this->assertSame( $user_id, get_current_user_id() );

		return $user_id;
	}

	private function saved_locale( $user_id ) {
		return get_user_meta( $user_id, 'locale', true );
	}

	public function test_agent_sees_the_site_language_by_default() {
		$user_id = $this->log_in();

		$this->assertSame( '', $this->saved_locale( $user_id ) );
		$this->assertSame( get_locale(), get_user_locale( $user_id ) );
	}

	/**
	 * @dataProvider wordpress_locales
	 */
	public function test_setting_applies_when_no_agent_locale_is_sent( $locale ) {
		$this->assertSame( $locale, get_user_locale( $this->log_in( $locale ) ) );
	}

	/**
	 * @dataProvider wordpress_locales
	 */
	public function test_agent_locale_is_used_when_the_site_has_it( $locale ) {
		$this->installed_locales = array( 'it_IT', $locale );

		$this->assertSame( $locale, get_user_locale( $this->log_in( 'it_IT', $locale ) ) );
	}

	public function wordpress_locales() {
		return array(
			'English, which needs no language files' => array( 'en_US' ),
			'language and region'                    => array( 'de_DE' ),
			'language only'                          => array( 'ckb' ),
			'formal variant'                         => array( 'de_DE_formal' ),
			'variant with digits'                    => array( 'pt_PT_ao90' ),
			'variant without a region'               => array( 'ca_valencia' ),
		);
	}

	/**
	 * @dataProvider agent_locales_without_language_files
	 */
	public function test_agent_locale_without_language_files( $requested, $installed, $setting, $expected ) {
		$this->installed_locales = $installed;

		$this->assertSame( $expected, $this->saved_locale( $this->log_in( $setting, $requested ) ) );
	}

	public function agent_locales_without_language_files() {
		return array(
			'falls back to the setting'               => array( 'ja', array( 'de_DE' ), 'en_US', 'en_US' ),
			'falls back to the site language'         => array( 'ja', array( 'de_DE' ), null, '' ),
			'English works without files'             => array( 'en_US', array( 'de_DE' ), 'de_DE', 'en_US' ),
			'regional English works without files'    => array( 'en_GB', array( 'de_DE' ), 'de_DE', 'en_GB' ),
			'same language, other variant'            => array( 'de_DE', array( 'de_DE_formal' ), 'en_US', 'de_DE_formal' ),
			'same language, other region'             => array( 'fr_CA', array( 'de_DE', 'fr_FR' ), 'en_US', 'fr_FR' ),
			'languages that share only first letters' => array( 'fr_FR', array( 'fur' ), 'en_US', 'en_US' ),
		);
	}

	public function test_site_locale_comes_before_other_installed_locales_of_the_same_language() {
		$this->installed_locales = array( 'de_AT', 'de_CH', 'de_DE_formal' );

		$site_locale = function () {
			return 'de_DE_formal';
		};

		add_filter( 'locale', $site_locale );
		$user_id = $this->log_in( 'en_US', 'de_DE' );
		remove_filter( 'locale', $site_locale );

		$this->assertSame( 'de_DE_formal', $this->saved_locale( $user_id ) );
	}

	public function test_invalid_setting_is_ignored() {
		$this->assertSame( '', $this->saved_locale( $this->log_in( 'de-DE' ) ) );
	}

	/**
	 * @dataProvider invalid_locales
	 */
	public function test_invalid_agent_locale_is_ignored( $locale ) {
		$this->installed_locales = array( 'de_DE', 'it_IT', $locale );

		$this->assertSame( 'it_IT', $this->saved_locale( $this->log_in( 'it_IT', $locale ) ) );
	}

	public function invalid_locales() {
		return array(
			'hyphen'            => array( 'de-DE' ),
			'lowercase region'  => array( 'de_de' ),
			'one letter'        => array( 'd' ),
			'spaces'            => array( '   ' ),
			'trailing new line' => array( "de_DE\n" ),
			'path'              => array( '../../de_DE' ),
			'long variant'      => array( 'de_DE_' . str_repeat( 'a', 9 ) ),
			'array'             => array( array( 'de_DE' ) ),
			'boolean'           => array( true ),
		);
	}

	public function test_each_login_replaces_the_language_of_the_one_before() {
		$this->installed_locales = array( 'fr_FR', 'es_ES' );

		$user_id = $this->log_in( null, 'fr_FR' );
		$this->assertSame( 'fr_FR', $this->saved_locale( $user_id ) );

		$this->assertSame( $user_id, $this->log_in( null, 'es_ES' ) );
		$this->assertSame( 'es_ES', $this->saved_locale( $user_id ) );

		$this->assertSame( $user_id, $this->log_in() );
		$this->assertSame( '', $this->saved_locale( $user_id ) );
	}

	public function test_filter_has_the_final_say() {
		$this->installed_locales = array( 'fr_FR' );
		$received                = array();

		add_filter(
			'trustedlogin/' . self::NS . '/support_user/locale',
			function ( $locale, $config, $requested_locale ) use ( &$received ) {
				$received[] = array( $locale, $config->ns(), $requested_locale );

				return 'es_ES';
			},
			10,
			3
		);

		$this->assertSame( 'es_ES', $this->saved_locale( $this->log_in( 'de_DE', 'fr_FR' ) ) );
		$this->assertSame( 'es_ES', $this->saved_locale( $this->log_in( 'de_DE', 'ja' ) ) );
		$this->assertSame( 'es_ES', $this->saved_locale( $this->log_in( 'de_DE', '../fr_FR' ) ) );

		$this->assertSame(
			array(
				array( 'fr_FR', self::NS, 'fr_FR' ),
				array( 'de_DE', self::NS, 'ja' ),
				array( 'de_DE', self::NS, '' ),
			),
			$received
		);
	}

	/**
	 * @dataProvider filter_values_without_a_locale
	 */
	public function test_filter_without_a_locale_uses_the_site_language( $value ) {
		$this->installed_locales = array( 'fr_FR' );

		$user_id = $this->log_in( 'de_DE', 'fr_FR' );
		$this->assertSame( 'fr_FR', $this->saved_locale( $user_id ) );

		add_filter(
			'trustedlogin/' . self::NS . '/support_user/locale',
			function () use ( $value ) {
				return $value;
			}
		);

		$this->log_in( 'de_DE', 'fr_FR' );
		$this->assertSame( '', $this->saved_locale( $user_id ) );
	}

	public function filter_values_without_a_locale() {
		return array(
			'empty string' => array( '' ),
			'null'         => array( null ),
		);
	}

	public function test_each_namespace_uses_its_own_setting() {
		$german  = $this->log_in( 'de_DE' );
		$default = $this->log_in( null, '', 'other-locale-vendor' );

		$this->assertNotSame( $german, $default );
		$this->assertSame( 'de_DE', $this->saved_locale( $german ) );
		$this->assertSame( '', $this->saved_locale( $default ) );
	}

	public function test_failed_logins_leave_the_language_alone() {
		$this->installed_locales = array( 'fr_FR', 'es_ES' );

		$user_id      = $this->log_in( null, 'fr_FR' );
		$config       = $this->config();
		$support_user = new SupportUser( $config, new Logging( $config ) );

		$this->assertWPError( $support_user->maybe_login( str_repeat( 'f', 64 ), 'es_ES' ) );
		$this->assertSame( 'fr_FR', $this->saved_locale( $user_id ) );
	}

	/**
	 * Sends a login request to the endpoint and returns the URL it redirects to.
	 *
	 * @param array $extra_fields Fields to add to the request.
	 */
	private function post_login( array $extra_fields ) {
		$config   = $this->config();
		$endpoint = new Endpoint( $config, new Logging( $config ) );
		$endpoint->update( 'locale-endpoint' );

		$_POST = array_merge(
			array(
				Endpoint::POST_ACTION_KEY     => Endpoint::POST_ACTION_VALUE,
				Endpoint::POST_ENDPOINT_KEY   => 'locale-endpoint',
				Endpoint::POST_IDENTIFIER_KEY => self::IDENTIFIER,
			),
			$extra_fields
		);

		$stop_at_redirect = function ( $location ) {
			throw new \RuntimeException( $location );
		};

		add_filter( 'wp_redirect', $stop_at_redirect );

		try {
			$endpoint->maybe_login_support();
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $stop_at_redirect );
		}

		$this->fail( 'The login request must end in a redirect.' );
	}

	/**
	 * @dataProvider login_requests
	 */
	public function test_login_request_sets_the_language( $extra_fields, $expected ) {
		$this->installed_locales = array( 'fr_FR' );

		$user_id = $this->grant_access( $this->config() );

		$this->assertStringContainsString( 'tl_notice=logged_in', $this->post_login( $extra_fields ) );
		$this->assertSame( $user_id, get_current_user_id() );
		$this->assertSame( $expected, $this->saved_locale( $user_id ) );
	}

	public function login_requests() {
		return array(
			'with the agent locale' => array( array( 'tl_locale' => 'fr_FR' ), 'fr_FR' ),
			'without the field'     => array( array(), '' ),
			'with an array'         => array( array( 'tl_locale' => array( 'fr_FR' ) ), '' ),
			'with markup'           => array( array( 'tl_locale' => '<b>fr_FR' ), 'fr_FR' ),
		);
	}

	public function test_visitor_who_is_already_logged_in_keeps_their_language() {
		$this->installed_locales = array( 'fr_FR' );

		$support_user_id = $this->grant_access( $this->config() );
		$admin_id        = self::factory()->user->create( array( 'role' => 'administrator' ) );

		update_user_meta( $admin_id, 'locale', 'de_DE' );
		wp_set_current_user( $admin_id );

		$this->assertStringContainsString( 'tl_notice=already_logged_in', $this->post_login( array( 'tl_locale' => 'fr_FR' ) ) );
		$this->assertSame( $admin_id, get_current_user_id() );
		$this->assertSame( 'de_DE', $this->saved_locale( $admin_id ) );
		$this->assertSame( '', $this->saved_locale( $support_user_id ) );
	}
}
