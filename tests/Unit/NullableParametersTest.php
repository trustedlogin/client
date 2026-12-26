<?php
/**
 * Optional parameters load without a notice on every supported PHP version.
 *
 * PHP 8.4 logs a deprecation for `Type $parameter = null`, and PHP 5.3 to 7.0
 * can't read `?Type $parameter = null`. An optional object has no type in the
 * signature, and the code checks its class.
 *
 * @group unit
 */

namespace TrustedLogin\Tests\Unit;

use PHPUnit\Framework\TestCase;

class NullableParametersTest extends TestCase {

	public function test_no_typed_parameter_defaults_to_null_without_a_question_mark() {
		$found = array();
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/src', \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $files as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$found = array_merge( $found, $this->find( file_get_contents( $file->getPathname() ), $file->getFilename() ) );
			}
		}

		$this->assertSame( array(), $found );
	}

	public function test_the_check_finds_such_a_parameter() {
		$this->assertSame( array( 'x.php: Config $b = null' ), $this->find( 'function a( $a = null, Config $b = null, ?Config $c = null ) {}', 'x.php' ) );
	}

	private function find( string $code, string $name ): array {
		preg_match_all( '/[(,]\s*([\\\\\w]+\s+&?\$\w+\s*=\s*null)\b/i', $code, $matches );

		return array_map(
			function ( $parameter ) use ( $name ) {
				return $name . ': ' . $parameter;
			},
			$matches[1]
		);
	}
}
