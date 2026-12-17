<?php
/**
 * Bootstrap for the pure-PHPUnit unit-test suite.
 *
 * Loads the project's Composer autoloader and stubs the WP API
 * surface that the SUT (TrustedLogin\LoginAttempts) reaches for
 * at runtime. The integration suite at tests/test-*.php runs
 * against a real WP test environment via tests/bootstrap.php —
 * keep these two bootstraps separate so the unit suite has no
 * implicit WP cost.
 */

// Every src/ file starts with `if (!defined('ABSPATH')) exit;` —
// define it before loading the autoloader so SUT classes load
// instead of silently aborting.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

if ( ! defined( 'TL_DOING_TESTS' ) ) {
	define( 'TL_DOING_TESTS', true );
}

// WP time-window constants used by Config defaults / decay validation.
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}
if ( ! defined( 'HOUR_IN_SECONDS' ) ) {
	define( 'HOUR_IN_SECONDS', 60 * MINUTE_IN_SECONDS );
}
if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 24 * HOUR_IN_SECONDS );
}
if ( ! defined( 'WEEK_IN_SECONDS' ) ) {
	define( 'WEEK_IN_SECONDS', 7 * DAY_IN_SECONDS );
}
if ( ! defined( 'MONTH_IN_SECONDS' ) ) {
	define( 'MONTH_IN_SECONDS', 30 * DAY_IN_SECONDS );
}

// Form output uses esc_url + esc_html.
if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return '';
		}
		// Match real esc_url's permissive scheme handling — http and
		// https BOTH valid (vendor sites may legitimately be on
		// http; the vendor controls their own infrastructure).
		// javascript: / data: / file: / vbscript: rejected.
		if ( ! preg_match( '/^https?:\/\//i', $url ) ) {
			return '';
		}
		// URL-encode the characters that would break a CSS / HTML
		// attribute string context.
		return str_replace(
			array( '"', "'", '<', '>', ' ' ),
			array( '%22', '%27', '%3C', '%3E', '%20' ),
			$url
		);
	}
}
if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = '' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = '' ) { return (string) $text; }
}
if ( ! function_exists( 'wp_kses_bad_protocol' ) ) {
	function wp_kses_bad_protocol( $string, $allowed_protocols ) {
		// Tiny safe-list approximation: empty out the URL if it doesn't
		// start with one of the allowed schemes.
		$string = (string) $string;
		foreach ( (array) $allowed_protocols as $proto ) {
			if ( 0 === stripos( $string, $proto . ':' ) ) {
				return $string;
			}
		}
		return '';
	}
}
if ( ! function_exists( 'sanitize_title_with_dashes' ) ) {
	function sanitize_title_with_dashes( $title ) {
		$title = strtolower( (string) $title );
		return preg_replace( '/[^a-z0-9-]/', '-', $title );
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) { return $value; }
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( ...$args ) {}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( ...$args ) {}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( ...$args ) {}
}
if ( ! function_exists( 'get_site_url' ) ) {
	function get_site_url() { return 'https://example.test'; }
}
if ( ! function_exists( 'get_option' ) ) {
	// Tests seed values in $GLOBALS['tl_unit_options'].
	function get_option( $name, $default = false ) {
		return isset( $GLOBALS['tl_unit_options'][ $name ] ) ? $GLOBALS['tl_unit_options'][ $name ] : $default;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $name ) {
		unset( $GLOBALS['tl_unit_options'][ $name ] );
		return true;
	}
}
// Single-site WordPress: ms_is_switched() is deliberately not defined.
if ( ! function_exists( 'get_users' ) ) {
	// Records its arguments. Tests seed the answer in $GLOBALS['tl_unit_users'].
	function get_users( $args = array() ) {
		$GLOBALS['tl_unit_get_users_args'] = $args;

		return isset( $GLOBALS['tl_unit_users'] ) ? $GLOBALS['tl_unit_users'] : array();
	}
}
if ( ! function_exists( 'get_user_option' ) ) {
	// Tests seed the values in $GLOBALS['tl_unit_user_options'], keyed by user ID, then by option name.
	function get_user_option( $option, $user_id = 0 ) {
		return isset( $GLOBALS['tl_unit_user_options'][ $user_id ][ $option ] ) ? $GLOBALS['tl_unit_user_options'][ $user_id ][ $option ] : false;
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() { return false; }
}
// Requests in the unit suite are plain HTTP.
if ( ! function_exists( 'is_ssl' ) ) {
	function is_ssl() { return false; }
}
if ( ! function_exists( 'flush_rewrite_rules' ) ) {
	function flush_rewrite_rules( $hard = true ) {
		$GLOBALS['tl_unit_rewrite_flushes'] = isset( $GLOBALS['tl_unit_rewrite_flushes'] ) ? $GLOBALS['tl_unit_rewrite_flushes'] + 1 : 1;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $name, $value ) { return true; }
}
if ( ! function_exists( 'plugin_dir_url' ) ) {
	function plugin_dir_url( $file ) { return 'https://example.test/wp-content/plugins/test/'; }
}
if ( ! function_exists( 'plugin_dir_path' ) ) {
	function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => sys_get_temp_dir(), 'baseurl' => 'https://example.test/uploads' ); }
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $dir ) { return is_dir( $dir ) || mkdir( $dir, 0755, true ); }
}
if ( ! function_exists( 'register_activation_hook' ) ) {
	function register_activation_hook( ...$args ) {}
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( ...$args ) {}
}

if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) {
			return array_map( 'wp_unslash', $value );
		}
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}

if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		$str = (string) $str;
		$str = preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $str ) );
		return trim( $str );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] )
			? $response['response']['code']
			: 0;
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) && isset( $response['body'] )
			? (string) $response['body']
			: '';
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof \WP_Error;
	}
}

if ( ! class_exists( '\WP_Error' ) ) {
	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code = '', $message = '' ) {
			$this->code    = (string) $code;
			$this->message = (string) $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}
}

// Stubs for the WP URL helpers used by Config::sanitize_webhook_url.
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		// Match WP behavior closely enough for our sanitizer's needs.
		return -1 === $component ? parse_url( $url ) : parse_url( $url, $component );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url, $protocols = null ) {
		$url = (string) $url;
		if ( '' === $url ) {
			return '';
		}
		$allowed = is_array( $protocols ) && ! empty( $protocols ) ? $protocols : array( 'http', 'https' );
		// Build a simple allowed-scheme regex.
		$pattern = '#^(' . implode( '|', array_map( 'preg_quote', $allowed ) ) . ')://#i';
		if ( ! preg_match( $pattern, $url ) ) {
			return '';
		}
		// Strip control chars (matches WP's intent — though WP strips
		// more aggressively; this keeps the unit test assertions stable).
		$url = preg_replace( '/[\x00-\x1F\x7F]/', '', $url );
		// Encode characters that would break attribute / header context.
		return str_replace(
			array( '"', "'", '<', '>', ' ' ),
			array( '%22', '%27', '%3C', '%3E', '%20' ),
			$url
		);
	}
}
if ( ! function_exists( 'wp_http_validate_url' ) ) {
	function wp_http_validate_url( $url ) {
		// Approximate WP's wp_http_validate_url for unit-test purposes:
		// require absolute URL with http or https scheme and a host.
		$parsed = parse_url( (string) $url );
		if ( ! is_array( $parsed ) || empty( $parsed['scheme'] ) || empty( $parsed['host'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $parsed['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		return $url;
	}
}
