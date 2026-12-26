<?php
/**
 * Reads and cleans WordPress's Site Health report for the tl-site-health operation.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The report under Tools > Site Health > Info, as its "Copy site info to
 * clipboard" button gives it: without the fields that are marked as private.
 *
 * Other plugins add to the report on the `debug_information` filter. Their
 * fields go through all of {@see LogCleaner}, and so do the names of the
 * fields, because a plugin can forget to mark a key as private. A plugin that
 * adds its part only in wp-admin is not in the report, because the agent's
 * call is a REST request.
 */
final class SiteHealth {

	/**
	 * Bytes of the report, as JSON.
	 */
	const OUTPUT_LIMIT = 131072;

	/**
	 * Seconds to clean the report in.
	 */
	const TIME_LIMIT = 5;

	/**
	 * Address WordPress calls to see whether the site can reach it.
	 */
	const WORDPRESS_ORG = 'https://wordpress.org';

	/**
	 * Names of fields whose value is removed, besides those that {@see SecretName}
	 * knows. An author is not a credential.
	 */
	const PRIVATE_NAME = '/pass|pwd|secret|token|auth(?!or(?!i))|key|cookie|session|credential|licen[cs]e|salt|signature|webhook/i';

	/**
	 * A version number. One with four parts looks like an IP address.
	 */
	const VERSION = '/^v?\d{1,8}(?:\.\d{1,8}){0,5}(?:[-+.]?[a-z][\w.+-]{0,20})?$/iD';

	/**
	 * Output schema.
	 *
	 * @return array
	 */
	public static function output_schema(): array {
		$str = array( 'type' => 'string' );

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'sections'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'id'     => $str,
							'label'  => $str,
							'fields' => array(
								'type'  => 'array',
								'items' => array(
									'type'                 => 'object',
									'additionalProperties' => false,
									'properties'           => array(
										'name'  => $str,
										'value' => $str,
									),
								),
							),
						),
					),
				),
				// True when a plugin failed while it added its part. Then only WordPress's own part is here.
				'plugin_failed'   => array( 'type' => 'boolean' ),
				'fields_left_out' => array( 'type' => 'integer' ),
				'truncated'       => array( 'type' => 'boolean' ),
			),
		);
	}

	/**
	 * Reads the report.
	 *
	 * @param float $seconds Time to clean it in.
	 *
	 * @return array
	 */
	public static function read( float $seconds = self::TIME_LIMIT ): array {
		$own    = self::from_wordpress();
		$info   = $own;
		$failed = false;

		// Some plugins store what they find, as Jetpack does with the site's address. The write is not carried out, and the report stays.
		$without_writes = static function ( $query ) {
			return Guard::is_read( (string) $query ) ? $query : '';
		};

		add_filter( 'query', $without_writes, PHP_INT_MAX - 1 );

		try {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's filter. See from_wordpress().
			$filtered = apply_filters( 'debug_information', $own );
			$failed   = ! is_array( $filtered );
			$info     = $failed ? $own : $filtered;
		} catch ( \Throwable $e ) {
			$failed = true;
		} finally {
			remove_filter( 'query', $without_writes, PHP_INT_MAX - 1 );
		}

		$cleaner  = LogCleaner::for_site();
		$stop_at  = microtime( true ) + $seconds;
		$bytes    = 200;
		$left_out = 0;
		$is_cut   = false;
		$sections = array();

		foreach ( $info as $id => $section ) {
			$fields = is_array( $section ) && isset( $section['fields'] ) && is_array( $section['fields'] ) ? $section['fields'] : array();

			if ( ! empty( $section['private'] ) ) {
				$left_out += count( $fields );
				continue;
			}

			$label = isset( $section['label'] ) && is_scalar( $section['label'] ) ? (string) $section['label'] : '';
			// A plugin can change WordPress's labels too.
			$is_own_label = isset( $own[ $id ]['label'] ) && ( $section['label'] ?? null ) === $own[ $id ]['label'];

			$entry = array(
				'id'     => (string) $cleaner->value( self::text( $id ), false ),
				'label'  => (string) $cleaner->value( self::text( $label ), $is_own_label ),
				'fields' => array(),
			);
			$size  = strlen( (string) wp_json_encode( $entry ) ) + 1;

			foreach ( $fields as $name => $field ) {
				$is_own = isset( $own[ $id ]['fields'][ $name ] ) && $own[ $id ]['fields'][ $name ] === $field;

				// A plugin can change WordPress's fields too, but one that WordPress keeps private stays so.
				if ( ! is_array( $field ) || ! empty( $field['private'] ) || ! empty( $own[ $id ]['fields'][ $name ]['private'] ) ) {
					++$left_out;
					continue;
				}

				foreach ( self::values( $name, $field ) as $value ) {
					if ( microtime( true ) >= $stop_at ) {
						$is_cut = true;
						break 2;
					}

					$cleaned = self::clean( $cleaner, $value, $is_own );

					if ( null === $cleaned ) {
						++$left_out;
						continue;
					}

					$more = strlen( (string) wp_json_encode( $cleaned ) ) + 1;

					if ( $bytes + $size + $more > self::OUTPUT_LIMIT ) {
						$is_cut = true;
						continue;
					}

					$size             += $more;
					$entry['fields'][] = $cleaned;
				}
			}

			if ( $entry['fields'] ) {
				$bytes     += $size;
				$sections[] = $entry;
			}
		}

		return array(
			'sections'        => $sections,
			'plugin_failed'   => $failed,
			'fields_left_out' => $left_out,
			'truncated'       => $is_cut,
		);
	}

	/**
	 * WordPress's own part of the report.
	 *
	 * The filters are taken off meanwhile, so that what plugins add can be told
	 * apart and a plugin that fails does not cost this part too.
	 *
	 * @return array
	 */
	private static function from_wordpress(): array {
		// A REST request does not load these.
		foreach ( array( 'file', 'misc', 'plugin', 'update', 'class-wp-debug-data' ) as $file ) {
			require_once ABSPATH . "wp-admin/includes/{$file}.php";
		}

		// Without an answer, WordPress also looks up the address of wordpress.org, which can take seconds.
		$answer  = static function ( $response, $args, $url ) {
			return self::WORDPRESS_ORG === $url ? array() : $response;
		};
		$filters = array_intersect_key( $GLOBALS['wp_filter'], array_flip( array( 'debug_information', 'plugin_auto_update_debug_string', 'theme_auto_update_debug_string' ) ) );

		add_filter( 'pre_http_request', $answer, PHP_INT_MAX, 3 );

		foreach ( array_keys( $filters ) as $hook ) {
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}

		try {
			$info = \WP_Debug_Data::debug_data();
		} finally {
			remove_filter( 'pre_http_request', $answer, PHP_INT_MAX );

			foreach ( $filters as $hook => $filter ) {
				$GLOBALS['wp_filter'][ $hook ] = $filter; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Puts it back.
			}
		}

		unset( $info['wp-core']['fields']['dotorg_communication'] );

		// The page asks for the sizes of folders later. Until then they say that they are loading.
		foreach ( $info['wp-paths-sizes']['fields'] ?? array() as $name => $field ) {
			if ( 'loading...' === ( $field['debug'] ?? '' ) ) {
				unset( $info['wp-paths-sizes']['fields'][ $name ] );
			}
		}

		return $info;
	}

	/**
	 * The names and values of a field, as WordPress copies them. A list becomes one value for each entry.
	 *
	 * @param int|string $name  Name.
	 * @param array      $field Field.
	 *
	 * @return array<int, array{name: string, label: string, value: string}>
	 */
	private static function values( $name, array $field ): array {
		$label  = isset( $field['label'] ) && is_scalar( $field['label'] ) ? self::text( $field['label'] ) : '';
		$name   = is_int( $name ) ? $label : self::text( $name );
		$data   = $field['debug'] ?? $field['value'] ?? '';
		$values = array();

		foreach ( is_array( $data ) ? $data : array( $data ) as $key => $value ) {
			$values[] = array(
				'name'  => is_array( $data ) ? $name . '.' . self::text( $key ) : $name,
				'label' => $label,
				'value' => self::text( $value ),
			);
		}

		return $values;
	}

	/**
	 * A value as text on one line, without HTML.
	 *
	 * @param mixed $value Value.
	 *
	 * @return string
	 */
	private static function text( $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? 'true' : 'false';
		}

		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		$text = trim( wp_strip_all_tags( wp_check_invalid_utf8( $text, true ), true ) );

		return '' === $text || 'null' === $text ? 'undefined' : $text;
	}

	/**
	 * Cleans a field.
	 *
	 * @param LogCleaner $cleaner Cleaner.
	 * @param array      $field   Name, label and value.
	 * @param bool       $is_own  Whether it is WordPress's own.
	 *
	 * @return array{name: string, value: string}|null Null when it can't be cleaned.
	 */
	private static function clean( LogCleaner $cleaner, array $field, bool $is_own ): ?array {
		$names      = $field['name'] . ' ' . $field['label'];
		$value      = $field['value'];
		$is_state   = (bool) preg_match( LogCleaner::STATE, $value );
		$is_version = preg_match( '/version/i', $names ) && preg_match( self::VERSION, $value );
		$is_private = ! $is_own && ! $is_state && ( preg_match( self::PRIVATE_NAME, $names ) || SecretName::matches( $field['name'] ) || SecretName::matches( $field['label'] ) );
		$name       = $cleaner->value( $field['name'], $is_own );

		if ( $is_private ) {
			$value = '[redacted]';
		} elseif ( $is_own || ! ( $is_state || $is_version ) ) {
			$value = $cleaner->value( $value, $is_own );
		}

		return null === $name || null === $value ? null : array(
			'name'  => $name,
			'value' => $value,
		);
	}
}
