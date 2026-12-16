<?php
/**
 * Tests for {@see Utils::sanitize_locale()}.
 */

namespace TrustedLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;
use TrustedLogin\Utils;

/**
 * @group unit
 */
class UtilsLocaleTest extends TestCase {

	/**
	 * @covers \TrustedLogin\Utils::sanitize_locale
	 * @dataProvider wordpress_locales
	 */
	public function test_sanitize_locale_returns_wordpress_locales( $locale ) {
		$this->assertSame( $locale, Utils::sanitize_locale( $locale ) );
	}

	public function wordpress_locales() {
		return array(
			'language'                     => array( 'ja' ),
			'three-letter language'        => array( 'ckb' ),
			'language and region'          => array( 'de_DE' ),
			'language, region and variant' => array( 'de_DE_formal' ),
			'variant with digits'          => array( 'pt_PT_ao90' ),
			'language and variant'         => array( 'ca_valencia' ),
		);
	}

	/**
	 * @covers \TrustedLogin\Utils::sanitize_locale
	 * @dataProvider values_that_are_not_locales
	 */
	public function test_sanitize_locale_returns_empty_string_for_other_values( $value ) {
		$this->assertSame( '', Utils::sanitize_locale( $value ) );
	}

	public function values_that_are_not_locales() {
		return array(
			'empty string'      => array( '' ),
			'hyphen'            => array( 'de-DE' ),
			'lowercase region'  => array( 'de_de' ),
			'one letter'        => array( 'd' ),
			'spaces'            => array( '   ' ),
			'trailing new line' => array( "de_DE\n" ),
			'path'              => array( '../../de_DE' ),
			'long variant'      => array( 'de_DE_' . str_repeat( 'a', 9 ) ),
			'array'             => array( array( 'de_DE' ) ),
			'boolean'           => array( true ),
			'null'              => array( null ),
		);
	}
}
