<?php
/**
 * Encoding helpers shared by the agent module.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Base64url, canonical JSON, normalized URLs and random ids.
 */
final class Codec {

	/**
	 * Encodes bytes as base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 *
	 * @return string
	 */
	public static function b64url_encode( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Wire encoding for signatures and sealed payloads.
	}

	/**
	 * Decodes base64url. Padding and the standard alphabet are refused.
	 *
	 * @param string $text Encoded text.
	 *
	 * @return string|null Raw bytes, or null when the text is not base64url.
	 */
	public static function b64url_decode( string $text ): ?string {
		if ( '' === $text || ! preg_match( '/^[A-Za-z0-9_-]+$/', $text ) || 1 === strlen( $text ) % 4 ) {
			return null;
		}

		$decoded = base64_decode( strtr( $text, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Wire encoding for signatures and sealed payloads.

		return false === $decoded ? null : $decoded;
	}

	/**
	 * Encodes a value as canonical JSON: object keys sorted by byte order at
	 * every depth, lists kept in order, no whitespace.
	 *
	 * Associative arrays and objects become JSON objects. A PHP list becomes a
	 * JSON list. An empty PHP array becomes `[]`; pass `new \stdClass()` for `{}`.
	 *
	 * @param mixed $value Value to encode.
	 *
	 * @return string
	 */
	public static function canonical_json( $value ): string {
		return (string) wp_json_encode( self::canonicalize( $value ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Sorts object keys recursively.
	 *
	 * @param mixed $value Value.
	 *
	 * @return mixed
	 */
	private static function canonicalize( $value ) {
		if ( $value instanceof \stdClass ) {
			$value = (array) $value;
			if ( array() === $value ) {
				return new \stdClass();
			}
			ksort( $value, SORT_STRING );
			$out = new \stdClass();
			foreach ( $value as $key => $item ) {
				$out->{$key} = self::canonicalize( $item );
			}
			return $out;
		}

		if ( ! is_array( $value ) ) {
			return $value;
		}

		if ( self::is_list( $value ) ) {
			return array_map( array( __CLASS__, 'canonicalize' ), $value );
		}

		ksort( $value, SORT_STRING );
		$out = new \stdClass();
		foreach ( $value as $key => $item ) {
			$out->{$key} = self::canonicalize( $item );
		}

		return $out;
	}

	/**
	 * Whether an array is a list (keys 0..n-1 in order).
	 *
	 * @param array $value Array.
	 *
	 * @return bool
	 */
	public static function is_list( array $value ): bool {
		$expected = 0;
		foreach ( $value as $key => $unused ) {
			if ( $key !== $expected ) {
				return false;
			}
			++$expected;
		}
		return true;
	}

	/**
	 * Converts a JSON schema array into a value whose canonical JSON keeps
	 * empty schemas and empty `properties` as objects.
	 *
	 * @param mixed    $schema  Schema.
	 * @param string[] $without Keywords to leave out of every schema in it. A property with such a name stays.
	 *
	 * @return mixed
	 */
	public static function schema_value( $schema, array $without = array() ) {
		if ( ! is_array( $schema ) ) {
			return $schema;
		}

		$out = new \stdClass();
		foreach ( $schema as $key => $item ) {
			if ( in_array( (string) $key, $without, true ) ) {
				continue;
			}

			if ( in_array( $key, array( 'properties', 'patternProperties' ), true ) && is_array( $item ) ) {
				$props = new \stdClass();
				foreach ( $item as $prop_name => $prop_schema ) {
					$props->{$prop_name} = self::schema_value( $prop_schema, $without );
				}
				$out->{$key} = $props;
			} elseif ( in_array( $key, array( 'items', 'additionalProperties' ), true ) && is_array( $item ) ) {
				$out->{$key} = self::schema_value( $item, $without );
			} elseif ( in_array( $key, array( 'anyOf', 'oneOf', 'allOf' ), true ) && is_array( $item ) ) {
				$choices = array();
				foreach ( $item as $choice ) {
					$choices[] = self::schema_value( $choice, $without );
				}
				$out->{$key} = $choices;
			} else {
				$out->{$key} = $item;
			}
		}

		return $out;
	}

	/**
	 * Normalizes a URL into an audience: lowercase scheme and host, port only
	 * when not the scheme default, path kept, no trailing slash.
	 *
	 * @param string $url URL.
	 *
	 * @return string Empty string when the URL cannot be parsed.
	 */
	public static function normalize_audience( string $url ): string {
		$parts = wp_parse_url( $url );

		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		// Before PHP 8.2, strtolower() can break letters outside a to z, depending on the server's language.
		$host   = strtr( $parts['host'], 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz' );
		$scheme = strtolower( $parts['scheme'] );
		$port   = isset( $parts['port'] ) ? (int) $parts['port'] : 0;

		$default_port = ( 'https' === $scheme ) ? 443 : ( 'http' === $scheme ? 80 : 0 );

		$audience = $scheme . '://' . $host;

		if ( $port && $port !== $default_port ) {
			$audience .= ':' . $port;
		}

		$path = isset( $parts['path'] ) ? rtrim( $parts['path'], '/' ) : '';

		return $audience . $path;
	}

	/**
	 * This site's audience: the site address in the settings, and https when
	 * the site is open over https, as WordPress does. home_url() would do the
	 * same and then let plugins change the address, for example to add the
	 * language, and they do that in some requests and not in others. Every
	 * request has to give the same audience.
	 *
	 * @return string
	 */
	public static function site_audience(): string {
		$home = (string) get_option( 'home' );

		return self::normalize_audience( is_ssl() ? set_url_scheme( $home, 'https' ) : $home );
	}

	/**
	 * A random 32-hex id.
	 *
	 * @return string
	 */
	public static function random_id(): string {
		return bin2hex( random_bytes( 16 ) );
	}

	/**
	 * A random code of 10 characters, 50 bits, that a person can read out. It
	 * has no I, O, 0 or 1.
	 *
	 * @return string
	 */
	public static function random_code(): string {
		$characters = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
		$code       = '';

		foreach ( str_split( random_bytes( 10 ) ) as $byte ) {
			$code .= $characters[ ord( $byte ) % 32 ];
		}

		return $code;
	}

	/**
	 * Whether a value is a lowercase hex string of the given length.
	 *
	 * @param mixed $value  Value.
	 * @param int   $length Expected length.
	 *
	 * @return bool
	 */
	public static function is_hex( $value, int $length ): bool {
		return is_string( $value ) && strlen( $value ) === $length && (bool) preg_match( '/^[0-9a-f]+$/', $value );
	}

	/**
	 * Key id for a raw Ed25519 public key: first 16 hex characters of SHA-256.
	 *
	 * @param string $raw_public_key 32 raw bytes.
	 *
	 * @return string
	 */
	public static function key_id( string $raw_public_key ): string {
		return substr( hash( 'sha256', $raw_public_key ), 0, 16 );
	}
}
