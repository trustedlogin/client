<?php
/**
 * Which version of a vendor's code runs.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Names the version of the functions a vendor gives to an operation. It is
 * part of the operation's hash, so after an update of the plugin the customer
 * allows the operation again.
 *
 * The version of the plugin says more than the file of the function: most
 * functions call others in other files. It is also the same on each server of
 * a site, wherever the plugin's folder is. Code that belongs to no plugin or
 * theme with a version is known by the content of its file.
 */
final class Implementation {

	/**
	 * Versions by folder or file, with resolved links.
	 *
	 * @var array<string, string>|null
	 */
	private $versions;

	/**
	 * The versions of all functions of an operation.
	 *
	 * @param array $callbacks Callables.
	 *
	 * @return string Empty when they are all WordPress's or PHP's own.
	 */
	public function version( array $callbacks ): string {
		$versions = array();

		foreach ( $callbacks as $callback ) {
			$file = self::file( $callback );

			if ( '' !== $file ) {
				$versions[] = $this->version_of( $file );
			}
		}

		sort( $versions );

		return implode( ' ', array_unique( $versions ) );
	}

	/**
	 * The file a callable is in, with resolved links.
	 *
	 * @param mixed $callback Callable.
	 *
	 * @return string Empty for a function of WordPress or PHP.
	 */
	private static function file( $callback ): string {
		$function = CustomCode::reflect( $callback );

		if ( ! $function && is_array( $callback ) && isset( $callback[0] ) ) {
			// A method that `__call()` answers.
			$name     = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			$function = class_exists( $name ) ? new \ReflectionClass( $name ) : null;
		}

		$file = $function ? (string) $function->getFileName() : '';

		return CustomCode::is_from_wordpress( wp_normalize_path( $file ) ) ? '' : self::resolve( $file );
	}

	/**
	 * A path with resolved links.
	 *
	 * @param string $path Path.
	 *
	 * @return string
	 */
	private static function resolve( string $path ): string {
		$real = realpath( $path );

		return wp_normalize_path( false === $real ? $path : $real );
	}

	/**
	 * The version of the plugin or theme a file is in.
	 *
	 * @param string $file File.
	 *
	 * @return string
	 */
	private function version_of( string $file ): string {
		foreach ( $this->versions() as $place => $version ) {
			if ( $file === $place || 0 === strpos( $file, $place . '/' ) ) {
				return $version;
			}
		}

		// Code from eval() has the name of the file that runs it, with more after it.
		$file = (string) preg_replace( '/\(\d+\) : .*$/D', '', $file );
		$hash = is_file( $file ) ? hash_file( 'sha256', $file ) : false;

		return is_string( $hash ) ? $hash : 'unknown';
	}

	/**
	 * Versions of the active plugins and the theme.
	 *
	 * @return array<string, string>
	 */
	private function versions(): array {
		if ( null !== $this->versions ) {
			return $this->versions;
		}

		$plugins = wp_get_active_and_valid_plugins();
		$plugins = is_multisite() ? array_merge( $plugins, wp_get_active_network_plugins() ) : $plugins;
		$found   = array();

		foreach ( $plugins as $file ) {
			// A plugin can be one file, without a folder.
			$place = dirname( $file ) === untrailingslashit( WP_PLUGIN_DIR ) ? $file : dirname( $file );

			$found[ self::resolve( $place ) ] = $file;
		}

		foreach ( wp_get_mu_plugins() as $file ) {
			$found[ self::resolve( $file ) ] = $file;
		}

		foreach ( array( get_stylesheet_directory(), get_template_directory() ) as $folder ) {
			$found[ self::resolve( $folder ) ] = $folder . '/style.css';
		}

		$this->versions = array();

		foreach ( $found as $place => $file ) {
			$header = is_file( $file ) ? get_file_data( $file, array( 'version' => 'Version' ) ) : array();

			if ( ! empty( $header['version'] ) ) {
				$this->versions[ $place ] = $header['version'];
			}
		}

		return $this->versions;
	}
}
