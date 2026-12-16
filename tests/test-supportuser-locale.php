<?php
/**
 * The `support_user/locale` setting and filter set the language support users see in the WordPress admin.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class SupportUserLocaleTest extends WP_UnitTestCase {

	const NS = 'locale-vendor';

	public function tearDown(): void {
		remove_all_filters( 'trustedlogin/' . self::NS . '/support_user/locale' );

		parent::tearDown();
	}

	/**
	 * @param mixed  $locale The `support_user/locale` setting, or null to leave the setting out.
	 * @param string $ns     Vendor namespace.
	 *
	 * @return SupportUser
	 */
	private function support_user( $locale = null, $ns = self::NS ) {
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

		if ( null !== $locale ) {
			$settings['support_user'] = array( 'locale' => $locale );
		}

		$config = new Config( $settings );
		$config->validate();

		return new SupportUser( $config, new Logging( $config ) );
	}

	/**
	 * @param SupportUser $support_user Support user handler.
	 *
	 * @return int ID of the created user.
	 */
	private function create( SupportUser $support_user ) {
		$user_id = $support_user->create();

		$this->assertIsInt( $user_id );

		return $user_id;
	}

	/**
	 * @dataProvider wordpress_locales
	 */
	public function test_support_user_gets_the_configured_locale( $locale ) {
		$user_id = $this->create( $this->support_user( $locale ) );

		$this->assertSame( $locale, get_user_locale( $user_id ) );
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

	public function test_support_user_keeps_the_site_language_by_default() {
		$user_id = $this->create( $this->support_user() );

		$this->assertSame( '', get_user_meta( $user_id, 'locale', true ) );
		$this->assertSame( get_locale(), get_user_locale( $user_id ) );
	}

	/**
	 * @dataProvider invalid_locales
	 */
	public function test_support_user_keeps_the_site_language_when_the_locale_is_invalid( $locale ) {
		$user_id = $this->create( $this->support_user( $locale ) );

		$this->assertSame( '', get_user_meta( $user_id, 'locale', true ) );
	}

	public function invalid_locales() {
		return array(
			'hyphen'            => array( 'de-DE' ),
			'lowercase region'  => array( 'de_de' ),
			'one letter'        => array( 'd' ),
			'spaces'            => array( '   ' ),
			'trailing new line' => array( "de_DE\n" ),
			'path'              => array( '../../de_DE' ),
			'array'             => array( array( 'de_DE' ) ),
			'boolean'           => array( true ),
		);
	}

	public function test_filter_replaces_the_configured_locale() {
		$received = array();

		add_filter(
			'trustedlogin/' . self::NS . '/support_user/locale',
			function ( $locale, $config ) use ( &$received ) {
				$received = array( $locale, $config->ns() );

				return 'es_ES';
			},
			10,
			2
		);

		$user_id = $this->create( $this->support_user( 'de_DE' ) );

		$this->assertSame( 'es_ES', get_user_locale( $user_id ) );
		$this->assertSame( array( 'de_DE', self::NS ), $received );
	}

	public function test_filter_returning_an_empty_string_uses_the_site_language() {
		add_filter( 'trustedlogin/' . self::NS . '/support_user/locale', '__return_empty_string' );

		$user_id = $this->create( $this->support_user( 'de_DE' ) );

		$this->assertSame( '', get_user_meta( $user_id, 'locale', true ) );
	}

	public function test_reused_support_user_gets_the_configured_locale() {
		$user_id = $this->create( $this->support_user() );

		$this->assertSame( $user_id, $this->create( $this->support_user( 'de_DE' ) ) );
		$this->assertSame( 'de_DE', get_user_locale( $user_id ) );
	}

	public function test_each_namespace_uses_its_own_locale() {
		$german  = $this->create( $this->support_user( 'de_DE' ) );
		$default = $this->create( $this->support_user( null, 'other-locale-vendor' ) );

		$this->assertSame( 'de_DE', get_user_locale( $german ) );
		$this->assertSame( '', get_user_meta( $default, 'locale', true ) );
	}
}
