<?php
/**
 * Values of this site that may never reach an agent.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the site's database credentials, keys and salts. Never calls
 * wp_salt(), which writes new salts when they are missing.
 */
final class Secrets {

	/**
	 * Shorter values match ordinary text too often to search for anywhere.
	 */
	const MIN_LENGTH = 8;

	const SALT_NAMES = array( 'auth', 'secure_auth', 'logged_in', 'nonce' );

	/**
	 * The database password and WordPress's keys and salts, when they are
	 * set to real values.
	 *
	 * @return string[]
	 */
	public static function site(): array {
		$values = array( defined( 'DB_PASSWORD' ) ? constant( 'DB_PASSWORD' ) : '' );

		foreach ( self::salt_names() as $name ) {
			$constant = strtoupper( $name );
			$values[] = defined( $constant ) ? constant( $constant ) : '';
		}

		return array_values( array_unique( array_filter( array_merge( $values, self::stored_salts() ), array( __CLASS__, 'is_long_enough' ) ) ) );
	}

	/**
	 * What to remove from an error log.
	 *
	 * @return array{secrets: string[], names: string[]} Secrets are removed
	 *                                                  wherever they appear, names only as whole words.
	 */
	public static function for_log(): array {
		$secrets = self::site();
		$names   = array();

		foreach ( array( 'DB_PASSWORD', 'DB_USER', 'DB_NAME', 'DB_HOST' ) as $constant ) {
			$names[] = defined( $constant ) ? constant( $constant ) : '';
		}

		// MySQL names the host without its port or socket.
		$names[] = strtok( (string) end( $names ), ':' );

		foreach ( get_defined_constants( true )['user'] ?? array() as $name => $value ) {
			if ( ! preg_match( '/_(?:KEY|SALT|SECRET|TOKEN|PASSWORD|PASS)$/', (string) $name ) ) {
				continue;
			}

			// Constants such as `ACME_CACHE_KEY` often hold a plain word, which can be the name of a plugin.
			$is_word = is_string( $value ) && preg_match( '/^[a-z _-]*$/i', $value );

			if ( self::is_long_enough( $value ) && ! $is_word ) {
				$secrets[] = $value;
			} else {
				$names[] = $value;
			}
		}

		$names = array_filter(
			$names,
			static function ( $name ) {
				return is_string( $name ) && strlen( $name ) >= 4 && preg_match( '//u', $name );
			}
		);

		return array(
			'secrets' => array_values( array_unique( $secrets ) ),
			'names'   => array_values( array_diff( array_unique( $names ), $secrets ) ),
		);
	}

	/**
	 * Values that no result may hold. A result with one is not sent at all, so
	 * a constant that ends in `_KEY` counts only when it looks like a key:
	 * many hold the name of an option or a cache, or a key that is public.
	 *
	 * @return string[]
	 */
	public static function for_results(): array {
		$secrets = self::site();

		foreach ( get_defined_constants( true )['user'] ?? array() as $name => $value ) {
			$name = (string) $name;

			if ( ! preg_match( '/_(?:KEY|SALT|SECRET|TOKEN|PASSWORD|PASS)$/', $name, $kind ) || ! self::is_long_enough( $value ) ) {
				continue;
			}

			$is_public = (bool) preg_match( '/(?:^|_)(?:PUBLIC|PUBLISHABLE|SITE)_KEY$/', $name );
			$is_name   = '_KEY' === $kind[0] && preg_match( '~^[a-z]++\d{0,3}+(?:[ _./:-]++[a-z]*+\d{0,3}+)*+$~iD', $value );
			$is_word   = (bool) preg_match( '/^[a-z _-]*$/iD', $value );

			if ( ! $is_public && ! $is_name && ! $is_word ) {
				$secrets[] = $value;
			}
		}

		return array_values( array_unique( $secrets ) );
	}

	/**
	 * Every way a value can be written in JSON, PHP code, HTML, an address or
	 * Base64, also inside a longer text, the longest first.
	 *
	 * @param string[] $values Values.
	 *
	 * @return string[]
	 */
	public static function forms( array $values ): array {
		$forms = array();

		foreach ( $values as $value ) {
			array_push(
				$forms,
				$value,
				addslashes( $value ),
				substr( (string) wp_json_encode( $value ), 1, -1 ),
				substr( (string) wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 1, -1 ),
				htmlspecialchars( $value, ENT_NOQUOTES ),
				htmlspecialchars( $value, ENT_COMPAT ),
				htmlspecialchars( $value, ENT_QUOTES ),
				rawurlencode( $value ),
				urlencode( $value ) // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.urlencode_urlencode -- Forms encode a space as a plus sign.
			);

			$forms = array_merge( $forms, self::in_base64( $value ) );
		}

		$forms = array_values( array_diff( array_unique( $forms ), array( '' ) ) );

		usort(
			$forms,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return $forms;
	}

	/**
	 * What Base64 makes of a value wherever it is in a longer text. Three bytes
	 * give four characters, so there are three ways. The characters at the
	 * ends that also depend on the text around the value are left out.
	 *
	 * @param string $value Value.
	 *
	 * @return string[] Each also as Base64 for addresses, with `-` and `_`.
	 */
	private static function in_base64( string $value ): array {
		$forms = array();

		for ( $before = 0; $before < 3; $before++ ) {
			$text  = base64_encode( str_repeat( "\0", $before ) . $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Finds a secret that was written this way.
			$first = (int) ceil( $before * 8 / 6 );
			$end   = intdiv( ( $before + strlen( $value ) ) * 8, 6 );

			$forms[] = substr( $text, $first, $end - $first );
			$forms[] = strtr( (string) end( $forms ), '+/', '-_' );
		}

		return $forms;
	}

	/**
	 * Whether a value is a secret and long enough to search for.
	 *
	 * @param mixed $value Value.
	 *
	 * @return bool
	 */
	private static function is_long_enough( $value ): bool {
		return is_string( $value ) && strlen( $value ) >= self::MIN_LENGTH && 'put your unique phrase here' !== $value;
	}

	/**
	 * Names WordPress stores its keys and salts under.
	 *
	 * @return string[]
	 */
	private static function salt_names(): array {
		$names = array();

		foreach ( self::SALT_NAMES as $scheme ) {
			$names[] = $scheme . '_key';
			$names[] = $scheme . '_salt';
		}

		return $names;
	}

	/**
	 * Keys and salts in the database, where WordPress keeps them when
	 * wp-config.php has none.
	 *
	 * @return string[]
	 */
	private static function stored_salts(): array {
		global $wpdb;

		$names = self::salt_names();
		$in    = implode( ',', array_fill( 0, count( $names ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL -- Reads stored salts without the side effects of wp_salt().
		$sql = is_multisite()
			? $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key IN ({$in})", $names )
			: $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name IN ({$in})", $names );

		return $wpdb->get_col( (string) $sql );
		// phpcs:enable
	}
}
