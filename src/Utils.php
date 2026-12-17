<?php
/**
 * Class Utils
 *
 * @package GravityView\TrustedLogin\Client
 *
 * @copyright 2024 Katz Web Services, Inc.
 */

namespace TrustedLogin;

/**
 * Class Utils
 *
 * @since 1.7.0
 */
class Utils {

	/**
	 * The site's WordPress version, once {@see Utils::get_wp_version()} has read it.
	 *
	 * @since 1.12.0
	 *
	 * @var string|null
	 */
	private static $wp_version = null;

	/**
	 * Wrapper around {@see get_transient()}. Transient is stored as an option {@see self::set_transient()} in order to avoid object caching issues.
	 * Raw SQL query (taken from WordPress core) is used in order to avoid object caching issues, such as with the Redis Object Cache plugin.
	 *
	 * @since 1.7.0
	 *
	 * @param string $transient Transient name.
	 *
	 * @return mixed|false Transient value or false if not set.
	 */
	public static function get_transient( $transient ) {
		global $wpdb;

		if ( ! is_string( $transient ) ) {
			return false;
		}

		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$pre = apply_filters( "pre_transient_{$transient}", false, $transient );

		if ( false !== $pre ) {
			return $pre;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT option_value FROM `$wpdb->options` WHERE option_name = %s LIMIT 1", $transient ) );

		if ( ! is_object( $row ) ) {
			return false;
		}

		$data = maybe_unserialize( $row->option_value );

		$value = self::retrieve_value_and_maybe_expire_transient( $transient, $data );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		return apply_filters( "transient_{$transient}", $value, $transient );
	}

	/**
	 * Wrapper around {@see set_transient()}. Transient is stored as an option in order to avoid object caching issues.
	 * Raw SQL query (taken from WordPress core) is used in order to avoid object caching issues, such as with the Redis Object Cache plugin.
	 *
	 * @since 1.7.0
	 *
	 * @param string $transient  Transient name.
	 * @param mixed  $value      Transient value.
	 * @param int    $expiration (optional) Time until expiration in seconds. Default: 0 (no expiration).
	 *
	 * @return bool True if the value was set, false otherwise.
	 */
	public static function set_transient( $transient, $value, $expiration = 0 ) {
		global $wpdb;

		if ( ! is_string( $transient ) ) {
			return false;
		}

		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		wp_protect_special_option( $transient );

		$expiration = (int) $expiration;

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$value = apply_filters( "pre_set_transient_{$transient}", $value, $expiration, $transient );

		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$expiration = apply_filters( "expiration_of_transient_{$transient}", $expiration, $value, $transient );

		$data = self::format_transient_data( $value, $expiration );

		// Insert or update the option.
		//
		// autoload='no' (mirrors WordPress core's set_transient behavior) so
		// transient rows don't get pulled into wp_load_alloptions on every
		// request. Reads here go direct to DB through {@see self::get_transient()}
		// to avoid object-cache issues, so autoload adds cost without benefit.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.DirectQuery
		$result = $wpdb->query( $wpdb->prepare( "INSERT INTO `$wpdb->options` (`option_name`, `option_value`, `autoload`) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE `option_name` = VALUES(`option_name`), `option_value` = VALUES(`option_value`), `autoload` = VALUES(`autoload`)", $transient, maybe_serialize( $data ), 'no' ) );

		if ( $result ) {
			do_action( "set_transient_{$transient}", $data['value'], $data['expiration'], $transient ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
			do_action( 'setted_transient', $transient, $data['value'], $data['expiration'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		}

		return $result;
	}

	/**
	 * Counterpart to {@see self::set_transient()} — deletes a TrustedLogin
	 * transient by name. Because {@see self::set_transient()} stores the
	 * entry as a regular option (not the core transient API), plain
	 * `delete_option()` is the correct cache-busting primitive. This
	 * wrapper exists so callers don't need to know about the internal
	 * representation.
	 *
	 * @since 1.10.0
	 *
	 * @param string $transient Transient name.
	 *
	 * @return bool True on successful delete, false on failure.
	 */
	public static function delete_transient( $transient ) {
		if ( ! is_string( $transient ) || '' === $transient ) {
			return false;
		}

		return delete_option( $transient );
	}

	/**
	 * Retrieves a value from the transient data and conditionally deletes transient if expired.
	 *
	 * @since 1.7.0
	 *
	 * @param string $transient      Transient name.
	 * @param mixed  $transient_data Transient data as stored in the database (unserialized).
	 *
	 * @return false|mixed
	 */
	private static function retrieve_value_and_maybe_expire_transient( $transient, $transient_data ) {

		if ( ! is_array( $transient_data ) ) {
			return false;
		}

		// If the transient lacks an expiration time or value, it's not a valid transient.
		if ( ! array_key_exists( 'expiration', $transient_data ) || ! array_key_exists( 'value', $transient_data ) ) {
			return false;
		}

		// If the transient has a non-zero expiration and has expired, delete it and return false.
		if ( 0 !== ( isset( $transient_data['expiration'] ) ? $transient_data['expiration'] : 0 ) && time() > $transient_data['expiration'] ) {
			delete_option( $transient );

			return false;
		}

		return $transient_data['value'];
	}

	/**
	 * Formats transient data for storage in the database.
	 *
	 * @since 1.7.0
	 *
	 * @param mixed $value      Transient value.
	 * @param int   $expiration (optional) Time until expiration in seconds. Default: 0 (no expiration).
	 *
	 * @return array
	 */
	private static function format_transient_data( $value, $expiration = 0 ) {
		return array(
			'expiration' => 0 === $expiration ? $expiration : time() + $expiration,
			'value'      => $value,
		);
	}

	/**
	 * Returns the HTTP user agent, sanitized.
	 *
	 * @since 1.8.0
	 *
	 * @param int $max_length The maximum length of the returned user agent string.
	 *
	 * @return string The user agent string, sanitized. Truncated at $max_length, if set.
	 */
	public static function get_user_agent( $max_length = 0 ) {

		if ( ! isset( $_SERVER['HTTP_USER_AGENT'] ) ) {
			return '';
		}

		$user_agent = wp_unslash( $_SERVER['HTTP_USER_AGENT'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$user_agent = sanitize_text_field( $user_agent );

		if ( ! $max_length ) {
			return $user_agent;
		}

		return substr( esc_attr( $user_agent ), 0, (int) $max_length );
	}

	/**
	 * Returns the IP address of the requester
	 *
	 * @since 1.8.0 Moved from SecurityChecks class to Utils class.
	 *
	 * @return null|string Returns null if REMOTE_ADDR isn't set, string IP address otherwise.
	 */
	public static function get_ip() {

		if ( ! isset( $_SERVER['REMOTE_ADDR'] ) ) {
			return null;
		}

		$ip = wp_unslash( $_SERVER['REMOTE_ADDR'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		$ip = trim( $ip );

		$ip = sanitize_text_field( $ip );

		if ( ! defined( 'TL_DOING_TESTS' ) ) {
			$ip = filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_NO_PRIV_RANGE );
		}

		return (string) $ip;
	}

	/**
	 * Sanitizes text. If the text is already sanitized, it is returned as is.
	 *
	 * This is faster alternative to {@see sanitize_title_with_dashes()}. We're not concerned with whether the text
	 * begins or ends with a dash, or if it has multiple dashes in a row. We're only concerned with whether the text
	 * contains characters that are not a-z, 0-9, a hyphen, or an underscore.
	 *
	 * @since 1.8.0
	 *
	 * @param string $text The text to sanitize.
	 *
	 * @return string The sanitized role name. Sanitized with {@uses sanitize_title_with_dashes}.
	 */
	public static function sanitize_with_dashes( $text ) {

		preg_match( '/[^a-z0-9_-]/', $text, $matches );

		// If the text is already sanitized, return it. This saves a minor amount of processing.
		if ( empty( $matches ) ) {
			return $text;
		}

		return sanitize_title_with_dashes( $text );
	}

	/**
	 * The format of a WordPress locale: a language, then an optional region and an optional variant.
	 *
	 * Matches "ja", "de_DE", "de_DE_formal", and "ca_valencia".
	 *
	 * @since 1.12.0
	 */
	const LOCALE_PATTERN = '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]{3,8})?$/D';

	/**
	 * Returns the locale if it has the format of a WordPress locale.
	 *
	 * @since 1.12.0
	 *
	 * @param mixed $locale Value to check.
	 *
	 * @return string The locale, or an empty string.
	 */
	public static function sanitize_locale( $locale ) {

		if ( ! is_string( $locale ) ) {
			return '';
		}

		$is_valid = preg_match( self::LOCALE_PATTERN, $locale );

		return $is_valid ? $locale : '';
	}

	/**
	 * Retrieves and sanitizes a parameter from $_POST or $_GET.
	 *
	 * Use this instead of $_REQUEST to avoid potential security issues related
	 * to $_REQUEST including $_COOKIE data. The sanitizer is named explicitly so
	 * each caller documents its expected shape; passing `null` (or the legacy
	 * `false`) disables sanitization.
	 *
	 * @since 1.8.0
	 *
	 * @param string             $param              The parameter to retrieve.
	 * @param callable|bool|null $sanitize_callback  Sanitizer applied to the raw (unslashed) value.
	 *                                               - callable: applied to scalars; arrays via {@see map_deep()}.
	 *                                               - `null` or `false`: no sanitization.
	 *                                               - `true` (legacy): equivalent to `'sanitize_text_field'`.
	 *                                               Default: `'sanitize_text_field'`.
	 *
	 * @return string|array|null The sanitized parameter value or null if not found.
	 */
	public static function get_request_param( $param, $sanitize_callback = 'sanitize_text_field' ) {
		$value = null;

		//phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( isset( $_POST[ $param ] ) ) {
			$value = wp_unslash( $_POST[ $param ] );
		} elseif ( isset( $_GET[ $param ] ) ) {
			$value = wp_unslash( $_GET[ $param ] );
		}
		//phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

		if ( null === $value ) {
			return null;
		}

		// Back-compat: previous signature was ($param, $sanitize = true). Map
		// legacy bool arguments to the equivalent callback semantics.
		if ( true === $sanitize_callback ) {
			$sanitize_callback = 'sanitize_text_field';
		} elseif ( false === $sanitize_callback ) {
			$sanitize_callback = null;
		}

		if ( null === $sanitize_callback ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			return call_user_func( $sanitize_callback, $value );
		}

		if ( function_exists( 'map_deep' ) ) {
			return map_deep( $value, $sanitize_callback );
		}

		// WordPress 4.3 and older have no map_deep().
		array_walk_recursive(
			$value,
			function ( &$item ) use ( $sanitize_callback ) {
				$item = call_user_func( $sanitize_callback, $item );
			}
		);

		return $value;
	}

	/**
	 * Returns the site part of an http(s) URL, for checking whether two URLs are on the same site.
	 *
	 * The host is lowercased and a leading "www." removed; the port is dropped when it is the scheme's default.
	 * So "https://WWW.Example.com:443/support/" and "https://example.com" both return "example.com:".
	 *
	 * Returns null for a URL that browsers could read as a different host than PHP does: one with a user name or
	 * password ("https://evil.test\@example.com"), or one whose text doesn't start with the scheme and host
	 * that parse_url() found (control characters, which PHP replaces).
	 *
	 * @since 1.12.0
	 *
	 * @param mixed $url URL.
	 *
	 * @return string|null "host:port", with an empty port for the default. Null when the URL isn't a plain http(s) URL.
	 */
	public static function get_url_site( $url ) {
		if ( ! is_string( $url ) ) {
			return null;
		}

		$parts = self::parse_url( $url );

		$is_http_url = is_array( $parts )
			&& isset( $parts['scheme'], $parts['host'] )
			&& in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true )
			&& ! isset( $parts['user'] )
			&& ! isset( $parts['pass'] );

		if ( ! $is_http_url ) {
			return null;
		}

		$has_port  = isset( $parts['port'] );
		$authority = $parts['scheme'] . '://' . $parts['host'] . ( $has_port ? ':' . $parts['port'] : '' );
		$rest      = (string) substr( $url, strlen( $authority ) );

		$is_plain_url = 0 === strpos( $url, $authority ) && ( '' === $rest || false !== strpos( '/?#', $rest[0] ) );

		if ( ! $is_plain_url ) {
			return null;
		}

		$scheme       = strtolower( $parts['scheme'] );
		$host         = strtolower( $parts['host'] );
		$default_port = ( 'https' === $scheme ) ? 443 : 80;
		$port         = ( $has_port && $default_port !== (int) $parts['port'] ) ? (string) $parts['port'] : '';

		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return $host . ':' . $port;
	}

	/**
	 * Parses a URL into its components, with the same result as wp_parse_url() in current WordPress.
	 *
	 * WordPress 4.3 and older don't have wp_parse_url(), and the one in 4.4 to 4.6 can't read "/page:1".
	 *
	 * @since 1.12.0
	 *
	 * @param string $url URL.
	 *
	 * @return array|false Components keyed by name, or false when the URL does not parse.
	 */
	public static function parse_url( $url ) {
		$url          = (string) $url;
		$placeholders = array();

		// PHP can't read some URLs that start with a slash, so they get a scheme and host while it does.
		if ( 0 === strpos( $url, '//' ) ) {
			$placeholders = array( 'scheme' => true );
			$url          = 'placeholder:' . $url;
		} elseif ( 0 === strpos( $url, '/' ) ) {
			$placeholders = array(
				'scheme' => true,
				'host'   => true,
			);
			$url          = 'placeholder://placeholder' . $url;
		}

		$parts = parse_url( $url ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- wp_parse_url() is not the same in every WordPress version.

		return is_array( $parts ) ? array_diff_key( $parts, $placeholders ) : false;
	}

	/**
	 * Returns one component of a URL.
	 *
	 * The URL is parsed once with {@see Utils::parse_url()} and the component is read from the result.
	 *
	 * @since 1.12.0
	 *
	 * @param string $url       URL.
	 * @param string $component One of "scheme", "host", "port", "user", "pass", "path", "query" or "fragment".
	 *
	 * @return string|int|null The component, or null when the URL does not parse or lacks that component.
	 */
	public static function get_url_part( $url, $component ) {
		$parts = self::parse_url( $url );

		if ( ! is_array( $parts ) || ! isset( $parts[ $component ] ) ) {
			return null;
		}

		return $parts[ $component ];
	}

	/**
	 * Returns the site's WordPress version.
	 *
	 * Read from WordPress's own version file, because plugins that hide the version can overwrite the global.
	 *
	 * @since 1.12.0
	 *
	 * @return string
	 */
	public static function get_wp_version() {
		if ( null === self::$wp_version ) {
			$wp_version = '';

			require ABSPATH . WPINC . '/version.php';

			self::$wp_version = (string) $wp_version;
		}

		return self::$wp_version;
	}

	/**
	 * Returns whether the current request is an Ajax request.
	 *
	 * Same result as wp_doing_ajax().
	 *
	 * @since 1.12.0
	 *
	 * @return bool
	 */
	public static function doing_ajax() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		return (bool) apply_filters( 'wp_doing_ajax', defined( 'DOING_AJAX' ) && DOING_AJAX );
	}

	/**
	 * Returns whether the current request is a WP-Cron request.
	 *
	 * Same result as wp_doing_cron().
	 *
	 * @since 1.12.0
	 *
	 * @return bool
	 */
	public static function doing_cron() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		return (bool) apply_filters( 'wp_doing_cron', defined( 'DOING_CRON' ) && DOING_CRON );
	}
}
