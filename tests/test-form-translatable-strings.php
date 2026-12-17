<?php
/**
 * Integration tests for the Grant Access screen sentences that name the
 * software developer (Form::get_auth_screen()): the access summary, the logo
 * link's title and the footer's support link.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class TrustedLoginFormTranslatableStringsTest extends WP_UnitTestCase {

	private const NS = 'translatable-strings-test';

	private const TITLE = 'Strings Test';

	/** @var Form */
	private $form;

	/** @var Config */
	private $config;

	/** @var callable */
	private $http_short_circuit;

	public function setUp(): void {
		parent::setUp();

		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin_id );
		}
		wp_set_current_user( $admin_id );

		// get_auth_screen() fetches the vendor's public key for users without support access.
		$this->http_short_circuit = static function () {
			return new \WP_Error( 'short_circuited', 'No network access in tests.' );
		};
		add_filter( 'pre_http_request', $this->http_short_circuit );

		$client = new Client( new Config( array(
			'role'   => 'editor',
			'auth'   => array( 'api_key' => '0123456789abcdef' ),
			'decay'  => WEEK_IN_SECONDS,
			'vendor' => array(
				'namespace'   => self::NS,
				'title'       => self::TITLE,
				'email'       => 'support+' . self::NS . '@example.test',
				'website'     => 'https://' . self::NS . '.example.test',
				'support_url' => 'https://' . self::NS . '.example.test/support/',
				'logo_url'    => 'https://' . self::NS . '.example.test/logo.png',
			),
		) ) );

		$ref          = new \ReflectionClass( '\TrustedLogin\Client' );
		$this->config = $this->reflect_get( $ref, $client, 'config' );
		$this->form   = new Form(
			$this->config,
			$this->reflect_get( $ref, $client, 'logging' ),
			$this->reflect_get( $ref, $client, 'support_user' ),
			$this->reflect_get( $ref, $client, 'site_access' )
		);
	}

	public function tearDown(): void {
		remove_filter( 'pre_http_request', $this->http_short_circuit );

		$prefix = 'trustedlogin/' . self::NS . '/';
		global $wp_filter;
		if ( is_array( $wp_filter ) ) {
			foreach ( array_keys( $wp_filter ) as $hook ) {
				if ( 0 === strpos( $hook, $prefix ) ) {
					remove_all_actions( $hook );
					remove_all_filters( $hook );
				}
			}
		}

		parent::tearDown();
	}

	private function reflect_get( \ReflectionClass $ref, $instance, string $name ) {
		$prop = $ref->getProperty( $name );
		$prop->setAccessible( true );
		return $prop->getValue( $instance );
	}

	public function test_sentences_name_the_software_developer() {
		$html = $this->form->get_auth_screen();

		$this->assertStringContainsString(
			'This will allow <strong>' . esc_html( $this->config->get_display_name() ) . '</strong> to:',
			$html
		);
		$this->assertStringContainsString( 'title="Visit the ' . self::TITLE . ' website (opens in a new tab)"', $html );
		$this->assertStringContainsString( '>Visit ' . self::TITLE . ' support</a>', $html );
	}

	public function test_sentences_are_translated() {
		$french = array(
			'This will allow %s to:'                    => 'Ceci autorisera %s à :',
			'Visit the %s website (opens in a new tab)' => 'Visiter le site de %s (nouvel onglet)',
			'Visit %s support'                          => 'Contacter le support de %s',
		);

		$translate = static function ( $translation, $text, $domain ) use ( $french ) {
			if ( 'trustedlogin' === $domain && isset( $french[ $text ] ) ) {
				return $french[ $text ];
			}

			return $translation;
		};

		add_filter( 'gettext', $translate, 10, 3 );

		try {
			$html = $this->form->get_auth_screen();
		} finally {
			remove_filter( 'gettext', $translate, 10 );
		}

		$this->assertStringContainsString(
			'Ceci autorisera <strong>' . esc_html( $this->config->get_display_name() ) . '</strong> à :',
			$html
		);
		$this->assertStringContainsString( 'title="Visiter le site de ' . self::TITLE . ' (nouvel onglet)"', $html );
		$this->assertStringContainsString( '>Contacter le support de ' . self::TITLE . '</a>', $html );
		$this->assertStringNotContainsString( 'This will allow', $html );
		$this->assertStringNotContainsString( 'Visit the ', $html );
		$this->assertStringNotContainsString( 'Visit ' . self::TITLE . ' support', $html );
	}
}
