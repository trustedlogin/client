<?php
/**
 * A second copy of the SDK, as a build tool puts it in another plugin of the vendor.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Tests\Helpers;

/**
 * Loads src/ again with a prefix before each namespace.
 */
final class AgentCopy {

	/**
	 * Makes the classes of a copy available, such as `CopyB\TrustedLogin\Client`.
	 *
	 * @param string $prefix  Prefix of its namespaces.
	 * @param array  $changes Text to replace in its code, to make it another version of the SDK.
	 *
	 * @return void
	 */
	public static function load( string $prefix, array $changes = array() ) {
		$folder = get_temp_dir() . strtolower( $prefix ) . '-' . getmypid() . '/';

		register_shutdown_function(
			static function () use ( $folder ) {
				array_map( 'unlink', glob( $folder . '*' ) );
				is_dir( $folder ) && rmdir( $folder );
			}
		);

		wp_mkdir_p( $folder );

		spl_autoload_register(
			static function ( $name ) use ( $prefix, $changes, $folder ) {
				if ( 0 !== strpos( $name, $prefix . '\TrustedLogin\\' ) ) {
					return;
				}

				$name = substr( $name, strlen( $prefix . '\TrustedLogin\\' ) );
				$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', $name ) . '.php';
				$code = preg_replace( '/(?<=^namespace |^use |\\\\)TrustedLogin(?=[\\\\;])/m', $prefix . '\TrustedLogin', (string) file_get_contents( $file ) );
				$copy = $folder . str_replace( '\\', '-', $name ) . '.php';

				file_put_contents( $copy, strtr( $code, $changes ) );
				require $copy;
			}
		);
	}
}
