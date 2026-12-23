<?php
/**
 * Read operations the SDK offers every vendor.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Utils;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `tl-environment`, `tl-plugins`, `tl-site-health` and `tl-php-errors`. Every
 * output field is named in the schema and filled here; nothing passes through
 * from WordPress or third-party data structures. `tl-site-health` is the
 * exception: it returns names and values that other plugins choose, cleaned.
 */
final class Builtins {

	const EXTENSIONS = array( 'curl', 'gd', 'imagick', 'intl', 'mbstring', 'openssl', 'sodium', 'zip' );

	const TEXT_LIMIT = 200;

	/**
	 * Operation definitions, keyed by name.
	 *
	 * @return array
	 */
	public function definitions(): array {
		$always_allowed = array( $this, 'permission' );

		$defs = array(
			'tl-environment' => array(
				'label'            => __( 'Read WordPress and server versions', 'trustedlogin' ),
				'description'      => __( 'WordPress, PHP and database versions, debug settings, PHP limits, HTTPS, permalinks, cache drop-ins and a fixed list of PHP extensions. No paths, hosts, keys or user data.', 'trustedlogin' ),
				'input_schema'     => array(),
				'output_schema'    => self::environment_schema(),
				'permission'       => $always_allowed,
				'execute'          => array( $this, 'environment' ),
				'deadline_seconds' => 5,
				'max_output_bytes' => 16384,
				'sensitive'        => false,
			),
			'tl-plugins'     => array(
				'label'            => __( 'List plugins and themes', 'trustedlogin' ),
				'description'      => is_multisite()
					? __( 'Plugins that run on this site with version, auto-update state and available updates as last checked, must-use plugins, drop-ins, and the active theme.', 'trustedlogin' )
					: __( 'Installed plugins with version, active and auto-update state, available updates as last checked, must-use plugins, drop-ins, and the active theme.', 'trustedlogin' ),
				'input_schema'     => array(),
				'output_schema'    => self::plugins_schema(),
				'permission'       => $always_allowed,
				'execute'          => array( $this, 'plugins' ),
				'deadline_seconds' => 10,
				'max_output_bytes' => 262144,
				'sensitive'        => false,
			),
		);

		if ( ! is_multisite() ) {
			$defs['tl-site-health'] = array(
				'label'            => __( 'Read the Site Health report', 'trustedlogin' ),
				'description'      => __( 'The information under Tools > Site Health > Info: WordPress, server, database, themes, plugins, settings in wp-config.php, and what some other plugins add to it. Fields marked as private are left out, and the rest is cleaned of secrets, server folders and personal data.', 'trustedlogin' ),
				'warning'          => __( 'Other plugins can add their own data to this report. It is cleaned before leaving your site, but cleaning cannot be perfect. The agent\'s AI provider will read it.', 'trustedlogin' ),
				'input_schema'     => array(),
				'output_schema'    => SiteHealth::output_schema(),
				'permission'       => $always_allowed,
				'execute'          => array( $this, 'site_health' ),
				'deadline_seconds' => 15,
				'max_output_bytes' => 140000,
				'sensitive'        => true,
			);
			$defs['tl-php-errors']  = array(
				'label'            => __( 'Read recent PHP errors', 'trustedlogin' ),
				'description'      => __( 'Recent errors, warnings and notices from this site\'s PHP error log, cleaned of secrets, server folders and personal data. If several sites share the log, errors that do not name a file of this site are left out and counted.', 'trustedlogin' ),
				'warning'          => __( 'Error messages can include visitor data. They are cleaned before leaving your site, but cleaning cannot be perfect. The agent\'s AI provider will read them.', 'trustedlogin' ),
				'input_schema'     => ErrorLog::input_schema(),
				'output_schema'    => ErrorLog::output_schema(),
				'permission'       => $always_allowed,
				'execute'          => array( $this, 'php_errors' ),
				'deadline_seconds' => 10,
				'max_output_bytes' => 70000,
				'sensitive'        => true,
			);
		}

		return $defs;
	}

	/**
	 * Built-ins need nothing beyond the grant listing them.
	 *
	 * @param Grant $grant Grant.
	 *
	 * @return bool
	 */
	public function permission( Grant $grant ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Operation callable signature.
		return true;
	}

	/**
	 * Caps and strips a text field.
	 *
	 * @param mixed $text Text.
	 *
	 * @return string
	 */
	private static function text( $text ): string {
		$clean = trim( wp_strip_all_tags( (string) $text ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, self::TEXT_LIMIT ) : substr( $clean, 0, self::TEXT_LIMIT );
	}

	/**
	 * Boolean value of a constant that may be undefined.
	 *
	 * @param string $name Constant.
	 *
	 * @return bool
	 */
	private static function const_bool( string $name ): bool {
		return defined( $name ) && (bool) constant( $name );
	}

	/**
	 * Output schema of tl-environment.
	 *
	 * @return array
	 */
	public static function environment_schema(): array {
		$str  = array( 'type' => 'string' );
		$bool = array( 'type' => 'boolean' );

		$extensions = array();
		foreach ( self::EXTENSIONS as $ext ) {
			$extensions[ $ext ] = $bool;
		}

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'wordpress_version'   => $str,
				'php_version'         => $str,
				'database'            => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'type'    => array(
							'type' => 'string',
							'enum' => array( 'mysql', 'mariadb', 'unknown' ),
						),
						'version' => $str,
					),
				),
				'multisite'           => $bool,
				'locale'              => $str,
				'timezone'            => $str,
				'debug'               => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'wp_debug'         => $bool,
						'wp_debug_log'     => $bool,
						'wp_debug_display' => $bool,
						'script_debug'     => $bool,
						'environment_type' => $str,
					),
				),
				'limits'              => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'memory_limit'        => $str,
						'wp_memory_limit'     => $str,
						'max_execution_time'  => $str,
						'upload_max_filesize' => $str,
						'post_max_size'       => $str,
						'max_input_vars'      => $str,
					),
				),
				'https'               => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'is_ssl'          => $bool,
						'home_uses_https' => $bool,
					),
				),
				'permalinks'          => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'plain'          => $bool,
						'trailing_slash' => $bool,
					),
				),
				'object_cache_dropin' => $bool,
				'page_cache_dropin'   => $bool,
				'php_extensions'      => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => $extensions,
				),
			),
		);
	}

	/**
	 * Runs tl-environment.
	 *
	 * @return array
	 */
	public function environment(): array {
		global $wpdb;

		$server = method_exists( $wpdb, 'db_server_info' ) ? (string) $wpdb->db_server_info() : '';
		$type   = '' === $server ? 'unknown' : ( false !== stripos( $server, 'mariadb' ) ? 'mariadb' : 'mysql' );

		// MariaDB through older client libraries reports `5.5.5-10.x.y-MariaDB`.
		$version_source = preg_replace( '/^5\.5\.5-/', '', $server );
		$db_version     = preg_match( '/(\d+\.\d+\.\d+)/', (string) $version_source, $m ) ? $m[1] : '';

		$permalink = (string) get_option( 'permalink_structure' );

		$extensions = array();
		foreach ( self::EXTENSIONS as $ext ) {
			$extensions[ $ext ] = extension_loaded( $ext );
		}

		return array(
			'wordpress_version'   => self::text( Utils::get_wp_version() ),
			'php_version'         => PHP_VERSION,
			'database'            => array(
				'type'    => $type,
				'version' => $db_version,
			),
			'multisite'           => is_multisite(),
			'locale'              => self::text( get_locale() ),
			'timezone'            => self::text( wp_timezone_string() ),
			'debug'               => array(
				'wp_debug'         => self::const_bool( 'WP_DEBUG' ),
				'wp_debug_log'     => self::const_bool( 'WP_DEBUG_LOG' ),
				'wp_debug_display' => self::const_bool( 'WP_DEBUG_DISPLAY' ),
				'script_debug'     => self::const_bool( 'SCRIPT_DEBUG' ),
				'environment_type' => self::text( wp_get_environment_type() ),
			),
			'limits'              => array(
				'memory_limit'        => self::text( ini_get( 'memory_limit' ) ),
				'wp_memory_limit'     => defined( 'WP_MEMORY_LIMIT' ) ? self::text( WP_MEMORY_LIMIT ) : '',
				'max_execution_time'  => self::text( ini_get( 'max_execution_time' ) ),
				'upload_max_filesize' => self::text( ini_get( 'upload_max_filesize' ) ),
				'post_max_size'       => self::text( ini_get( 'post_max_size' ) ),
				'max_input_vars'      => self::text( ini_get( 'max_input_vars' ) ),
			),
			'https'               => array(
				'is_ssl'          => is_ssl(),
				'home_uses_https' => 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME ),
			),
			'permalinks'          => array(
				'plain'          => '' === $permalink,
				'trailing_slash' => '' !== $permalink && '/' === substr( $permalink, -1 ),
			),
			'object_cache_dropin' => file_exists( WP_CONTENT_DIR . '/object-cache.php' ),
			'page_cache_dropin'   => file_exists( WP_CONTENT_DIR . '/advanced-cache.php' ),
			'php_extensions'      => $extensions,
		);
	}

	/**
	 * Output schema of tl-plugins.
	 *
	 * @return array
	 */
	public static function plugins_schema(): array {
		$str  = array( 'type' => 'string' );
		$bool = array( 'type' => 'boolean' );

		$file_name = array(
			'type'  => 'array',
			'items' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'file' => $str,
					'name' => $str,
				),
			),
		);

		$theme = array(
			'type'                 => array( 'object', 'null' ),
			'additionalProperties' => false,
			'properties'           => array(
				'stylesheet' => $str,
				'name'       => $str,
				'version'    => $str,
			),
		);

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'updates_checked_at' => array( 'type' => array( 'integer', 'null' ) ),
				'plugins'            => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'file'             => $str,
							'name'             => $str,
							'version'          => $str,
							'active'           => $bool,
							'network_active'   => $bool,
							'auto_update'      => $bool,
							// Null when WordPress has not looked for updates.
							'update_available' => array( 'type' => array( 'boolean', 'null' ) ),
							'update_version'   => $str,
						),
					),
				),
				'mu_plugins'         => $file_name,
				'dropins'            => $file_name,
				'theme'              => $theme,
				'parent_theme'       => $theme,
			),
		);
	}

	/**
	 * Runs tl-plugins.
	 *
	 * @param Grant $grant Grant.
	 *
	 * @return array
	 */
	public function plugins( Grant $grant ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Operation callable signature.
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active  = (array) get_option( 'active_plugins', array() );
		$network = is_multisite() ? array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) : array();
		$auto    = (array) get_site_option( 'auto_update_plugins', array() );

		// The stored update data, read as it is: no expiry check and no refresh.
		$updates = wp_using_ext_object_cache() ? wp_cache_get( 'update_plugins', 'site-transient' ) : get_site_option( '_site_transient_update_plugins' );
		$checked = is_object( $updates ) && ! empty( $updates->last_checked ) ? (int) $updates->last_checked : null;
		$pending = ( is_object( $updates ) && isset( $updates->response ) && is_array( $updates->response ) ) ? $updates->response : array();

		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$file              = (string) $file;
			$is_network_active = in_array( $file, $network, true );
			$is_active         = $is_network_active || in_array( $file, $active, true );

			// The network's other plugins are the business of its other sites.
			if ( is_multisite() && ! $is_active ) {
				continue;
			}

			$update_version = '';
			if ( isset( $pending[ $file ] ) && is_object( $pending[ $file ] ) && isset( $pending[ $file ]->new_version ) ) {
				$update_version = self::text( $pending[ $file ]->new_version );
			}

			$plugins[] = array(
				'file'             => self::text( $file ),
				'name'             => self::text( $data['Name'] ?? '' ),
				'version'          => self::text( $data['Version'] ?? '' ),
				'active'           => $is_active,
				'network_active'   => $is_network_active,
				'auto_update'      => in_array( $file, $auto, true ),
				'update_available' => null === $checked ? null : '' !== $update_version,
				'update_version'   => $update_version,
			);
		}

		$mu = array();
		foreach ( get_mu_plugins() as $file => $data ) {
			$mu[] = array(
				'file' => self::text( $file ),
				'name' => self::text( $data['Name'] ?? '' ),
			);
		}

		$dropins = array();
		foreach ( get_dropins() as $file => $data ) {
			$dropins[] = array(
				'file' => self::text( $file ),
				'name' => self::text( $data['Name'] ?? '' ),
			);
		}

		$theme  = wp_get_theme();
		$parent = $theme->exists() ? $theme->parent() : false;

		return array(
			'updates_checked_at' => $checked,
			'plugins'            => $plugins,
			'mu_plugins'         => $mu,
			'dropins'            => $dropins,
			'theme'              => $theme->exists() ? self::theme_fields( $theme ) : null,
			'parent_theme'       => $parent ? self::theme_fields( $parent ) : null,
		);
	}

	/**
	 * Theme fields.
	 *
	 * @param \WP_Theme $theme Theme.
	 *
	 * @return array
	 */
	private static function theme_fields( \WP_Theme $theme ): array {
		return array(
			'stylesheet' => self::text( $theme->get_stylesheet() ),
			'name'       => self::text( $theme->get( 'Name' ) ),
			'version'    => self::text( $theme->get( 'Version' ) ),
		);
	}

	/**
	 * Runs tl-site-health.
	 *
	 * @param Grant $grant Grant.
	 *
	 * @return array
	 */
	public function site_health( Grant $grant ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Operation callable signature.
		return SiteHealth::read();
	}

	/**
	 * Runs tl-php-errors.
	 *
	 * @param Grant $grant Grant.
	 * @param array $input Input.
	 *
	 * @return array
	 */
	public function php_errors( Grant $grant, array $input ): array {
		return ErrorLog::from_environment()->read( $input, time() );
	}
}
