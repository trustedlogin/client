<?php
/**
 * Reads and cleans recent PHP errors for the tl-php-errors operation.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Picks the log file from settings the request cannot influence, reads at
 * most the last 512 KB once, keeps only PHP and database error lines, and
 * cleans each line before shortening it.
 */
final class ErrorLog {

	const TAIL_BYTES = 524288;

	const LINE_LIMIT = 1000;

	const OUTPUT_LIMIT = 65536;

	const LEVELS = array(
		'PHP Fatal error'          => 'fatal',
		'PHP Parse error'          => 'parse',
		'PHP Warning'              => 'warning',
		'PHP Notice'               => 'notice',
		'PHP Deprecated'           => 'deprecated',
		'WordPress database error' => 'database',
	);

	const SALT_NAMES = array( 'auth', 'secure_auth', 'logged_in', 'nonce' );

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private $env;

	/**
	 * Constructor.
	 *
	 * @param array $env {
	 *     Settings that decide which file is read.
	 *
	 *     @type mixed        $wp_debug_log  Value of WP_DEBUG_LOG, or null when undefined.
	 *     @type string|false $ini_cfg       php.ini error_log (get_cfg_var).
	 *     @type string|false $ini_runtime   Runtime error_log (ini_get).
	 *     @type string[]     $secrets       Exact values to remove.
	 *     @type string       $abspath       ABSPATH.
	 *     @type string       $content_dir   WP_CONTENT_DIR.
	 *     @type string[]     $forbidden_dirs Directories the log may not be in.
	 *     @type string       $wp_config     Path of wp-config.php.
	 * }
	 */
	public function __construct( array $env ) {
		$this->env = $env;
	}

	/**
	 * Builds the reader from this site's settings.
	 *
	 * @return self
	 */
	public static function from_environment(): self {
		$wp_config = file_exists( ABSPATH . 'wp-config.php' ) ? ABSPATH . 'wp-config.php' : dirname( ABSPATH ) . '/wp-config.php';

		return new self(
			array(
				'wp_debug_log'   => defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : null,
				'ini_cfg'        => get_cfg_var( 'error_log' ),
				'ini_runtime'    => ini_get( 'error_log' ),
				'secrets'        => self::collect_secrets(),
				'abspath'        => ABSPATH,
				'content_dir'    => WP_CONTENT_DIR,
				'forbidden_dirs' => array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, get_theme_root() ),
				'wp_config'      => $wp_config,
			)
		);
	}

	/**
	 * Database credentials and salts, read without wp_salt(), which writes
	 * new salt options when they are missing.
	 *
	 * @return string[]
	 */
	public static function collect_secrets(): array {
		global $wpdb;

		$values = array();

		foreach ( array( 'DB_PASSWORD', 'DB_USER', 'DB_NAME', 'DB_HOST' ) as $name ) {
			if ( defined( $name ) ) {
				$values[] = (string) constant( $name );
			}
		}

		foreach ( array_keys( get_defined_constants() ) as $name ) {
			if ( preg_match( '/_(KEY|SALT)$/', $name ) ) {
				$value = constant( $name );
				if ( is_string( $value ) ) {
					$values[] = $value;
				}
			}
		}

		$option_names = array();
		foreach ( self::SALT_NAMES as $scheme ) {
			$option_names[] = $scheme . '_key';
			$option_names[] = $scheme . '_salt';
		}

		$in = implode( ',', array_fill( 0, count( $option_names ), '%s' ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Reads stored salts without the side effects of wp_salt().
		$stored = $wpdb->get_col( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name IN ({$in})", $option_names ) );

		if ( is_multisite() && ! empty( $wpdb->sitemeta ) ) {
			$stored = array_merge( $stored, $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key IN ({$in})", $option_names ) ) );
		}
		// phpcs:enable

		foreach ( $stored as $value ) {
			$values[] = (string) $value;
		}

		$values = array_values( array_unique( array_filter( $values, 'strlen' ) ) );

		usort(
			$values,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		return $values;
	}

	/**
	 * Input schema.
	 *
	 * @return array
	 */
	public static function input_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'since_minutes' => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 1440,
					'default' => 60,
				),
				'max_entries'   => array(
					'type'    => 'integer',
					'minimum' => 1,
					'maximum' => 100,
					'default' => 50,
				),
				'contains'      => array(
					'type'      => 'string',
					'minLength' => 3,
					'maxLength' => 64,
				),
			),
		);
	}

	/**
	 * Output schema.
	 *
	 * @return array
	 */
	public static function output_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'available'     => array( 'type' => 'boolean' ),
				'reason'        => array(
					'type' => 'string',
					'enum' => array( 'log_unavailable' ),
				),
				'source'        => array(
					'type' => 'string',
					'enum' => array( 'wp_debug_log', 'php_ini' ),
				),
				'truncated'     => array( 'type' => 'boolean' ),
				'lines_scanned' => array( 'type' => 'integer' ),
				'entries'       => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array(
							'time'    => array( 'type' => 'integer' ),
							'level'   => array(
								'type' => 'string',
								'enum' => array_values( self::LEVELS ),
							),
							'message' => array( 'type' => 'string' ),
							'count'   => array( 'type' => 'integer' ),
						),
					),
				),
			),
		);
	}

	/**
	 * The unavailable answer. Carries no detail.
	 *
	 * @return array
	 */
	private static function unavailable(): array {
		return array(
			'available' => false,
			'reason'    => 'log_unavailable',
		);
	}

	/**
	 * Which file to read and where it came from, or null.
	 *
	 * @return array{path: string, source: string}|null
	 */
	public function resolve(): ?array {
		$candidates = array();

		$setting = $this->env['wp_debug_log'];

		if ( null !== $setting && ( true === $setting || in_array( strtolower( (string) $setting ), array( 'true', '1' ), true ) ) ) {
			$candidates[] = array(
				'path'   => rtrim( (string) $this->env['content_dir'], '/' ) . '/debug.log',
				'source' => 'wp_debug_log',
			);
		} elseif ( is_string( $setting ) && '' !== $setting && ! in_array( strtolower( $setting ), array( 'false', '0' ), true ) ) {
			$candidates[] = array(
				'path'   => $setting,
				'source' => 'wp_debug_log',
			);
		}

		if ( is_string( $this->env['ini_cfg'] ) && '' !== $this->env['ini_cfg'] ) {
			$candidates[] = array(
				'path'   => $this->env['ini_cfg'],
				'source' => 'php_ini',
			);
		}

		$runtime = is_string( $this->env['ini_runtime'] ) ? $this->env['ini_runtime'] : '';

		if ( '' === $runtime ) {
			return null;
		}

		$chosen = null;
		foreach ( $candidates as $candidate ) {
			if ( $candidate['path'] === $runtime ) {
				$chosen = $candidate;
				break;
			}
		}

		if ( null === $chosen ) {
			return null;
		}

		$path = $chosen['path'];

		if ( '.log' !== substr( $path, -4 ) ) {
			return null;
		}

		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir refusals must not print warnings.
		if ( @is_link( $path ) || ! @is_file( $path ) || ! @is_readable( $path ) ) {
			return null;
		}

		$real = @realpath( $path );
		// phpcs:enable

		if ( false === $real ) {
			return null;
		}

		$wp_config = @realpath( (string) $this->env['wp_config'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( $wp_config && $real === $wp_config ) {
			return null;
		}

		foreach ( (array) $this->env['forbidden_dirs'] as $dir ) {
			$real_dir = @realpath( (string) $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( $real_dir && 0 === strpos( $real, rtrim( $real_dir, '/' ) . '/' ) ) {
				return null;
			}
		}

		return array(
			'path'   => $real,
			'source' => $chosen['source'],
		);
	}

	/**
	 * Runs the operation.
	 *
	 * @param array $input Validated input.
	 * @param int   $now   Current time.
	 *
	 * @return array
	 */
	public function read( array $input, int $now ): array {
		$since       = (int) ( $input['since_minutes'] ?? 60 );
		$max_entries = (int) ( $input['max_entries'] ?? 50 );
		$contains    = isset( $input['contains'] ) ? (string) $input['contains'] : '';

		$file = $this->resolve();

		if ( null === $file ) {
			return self::unavailable();
		}

		$block = $this->tail( $file['path'] );

		if ( null === $block ) {
			return self::unavailable();
		}

		$lines   = '' === $block ? array() : explode( "\n", $block );
		$scanned = count( $lines );
		$cutoff  = $now - $since * 60;
		$records = $this->parse( $lines, $cutoff, 'php_ini' === $file['source'] );

		$merged = array();
		foreach ( $records as $record ) {
			$message = $this->clean_record( $record );

			if ( '' !== $contains && false === stripos( $message, $contains ) ) {
				continue;
			}

			$key = $record['level'] . "\0" . $message;

			if ( isset( $merged[ $key ] ) ) {
				++$merged[ $key ]['count'];
				$merged[ $key ]['time'] = max( $merged[ $key ]['time'], $record['time'] );
				continue;
			}

			$merged[ $key ] = array(
				'time'    => $record['time'],
				'level'   => $record['level'],
				'message' => $message,
				'count'   => 1,
			);
		}

		$entries = array_values( $merged );

		usort(
			$entries,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);

		$truncated = count( $entries ) > $max_entries;
		$entries   = array_slice( $entries, 0, $max_entries );

		$kept  = array();
		$bytes = 200;
		foreach ( $entries as $entry ) {
			$size = strlen( (string) wp_json_encode( $entry ) ) + 1;
			if ( $bytes + $size > self::OUTPUT_LIMIT ) {
				$truncated = true;
				break;
			}
			$bytes += $size;
			$kept[] = $entry;
		}

		return array(
			'available'     => true,
			'source'        => $file['source'],
			'truncated'     => $truncated,
			'lines_scanned' => $scanned,
			'entries'       => $kept,
		);
	}

	/**
	 * Reads at most the last 512 KB once, drops the first partial line, and
	 * removes invalid UTF-8 and control characters.
	 *
	 * @param string $path File.
	 *
	 * @return string|null
	 */
	private function tail( string $path ): ?string {
		// phpcs:disable WordPress.WP.AlternativeFunctions,WordPress.PHP.NoSilencedErrors.Discouraged -- Bounded read of one local log file.
		$handle = @fopen( $path, 'rb' );

		if ( false === $handle ) {
			return null;
		}

		$stat   = fstat( $handle );
		$size   = is_array( $stat ) ? (int) $stat['size'] : 0;
		$offset = max( 0, $size - self::TAIL_BYTES );

		if ( $offset > 0 && 0 !== fseek( $handle, $offset ) ) {
			fclose( $handle );
			return null;
		}

		$block = $size > 0 ? fread( $handle, self::TAIL_BYTES ) : '';
		fclose( $handle );
		// phpcs:enable

		if ( false === $block ) {
			return null;
		}

		if ( $offset > 0 ) {
			$newline = strpos( $block, "\n" );
			$block   = false === $newline ? '' : substr( $block, $newline + 1 );
		}

		$block = mb_scrub( $block, 'UTF-8' );
		$block = str_replace( "\t", ' ', $block );
		$block = (string) preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/u', '', $block );

		return rtrim( $block, "\n" );
	}

	/**
	 * Groups lines into records: a qualifying error line plus, after a fatal,
	 * its `Stack trace:` and `#N` frame lines.
	 *
	 * @param string[] $lines    Lines.
	 * @param int      $cutoff   Oldest time kept.
	 * @param bool     $php_ini  Whether the log is the php.ini log, which may be shared.
	 *
	 * @return array[]
	 */
	private function parse( array $lines, int $cutoff, bool $php_ini ): array {
		$records = array();
		$current = null;

		$pattern = '/^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}) ([^\]]+)\] (PHP Fatal error|PHP Parse error|PHP Warning|PHP Notice|PHP Deprecated|WordPress database error):?\s*(.*)$/';

		foreach ( $lines as $line ) {
			$line = rtrim( $line, "\r" );

			if ( preg_match( $pattern, $line, $m ) ) {
				if ( $current ) {
					$records[] = $current;
				}
				$current = null;

				$time = self::parse_time( $m[1], $m[2] );

				if ( null === $time || $time < $cutoff ) {
					continue;
				}

				if ( $php_ini && ! $this->paths_inside_site( $line, true ) ) {
					continue;
				}

				$current = array(
					'time'   => $time,
					'level'  => self::LEVELS[ $m[3] ],
					'prefix' => $m[3],
					'text'   => $m[4],
					'frames' => array(),
				);
				continue;
			}

			$is_frame = ( 'Stack trace:' === trim( $line ) || preg_match( '/^#\d+ /', $line ) );

			if ( $current && 'fatal' === $current['level'] && $is_frame ) {
				if ( $php_ini && ! $this->paths_inside_site( $line, false ) ) {
					continue;
				}
				$current['frames'][] = trim( $line );
				continue;
			}

			if ( $current ) {
				$records[] = $current;
				$current   = null;
			}
		}

		if ( $current ) {
			$records[] = $current;
		}

		return $records;
	}

	/**
	 * Time of a log line.
	 *
	 * @param string $stamp Date and time.
	 * @param string $zone  Time zone.
	 *
	 * @return int|null
	 */
	private static function parse_time( string $stamp, string $zone ): ?int {
		try {
			$tz = new \DateTimeZone( $zone );
		} catch ( \Exception $e ) {
			return null;
		}

		$date = \DateTime::createFromFormat( 'd-M-Y H:i:s', $stamp, $tz );

		return $date ? $date->getTimestamp() : null;
	}

	/**
	 * Whether every file path in a line is inside this site's ABSPATH.
	 *
	 * @param string $line         Line.
	 * @param bool   $require_path Whether a line with no path is refused.
	 *
	 * @return bool
	 */
	private function paths_inside_site( string $line, bool $require_path ): bool {
		$root = realpath( (string) $this->env['abspath'] );

		if ( false === $root ) {
			return false;
		}

		$root = rtrim( $root, '/' ) . '/';

		if ( ! preg_match_all( '#(?<![\w.:/])(/[^\s:\'"(),]+)#', $line, $m ) ) {
			return ! $require_path;
		}

		foreach ( $m[1] as $path ) {
			$real = @realpath( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false === $real || 0 !== strpos( $real . '/', $root ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Cleans a record into its message.
	 *
	 * @param array $record Record.
	 *
	 * @return string
	 */
	private function clean_record( array $record ): string {
		$lines = array( $this->clean_line( $record['prefix'] . ': ' . $record['text'], false ) );

		foreach ( $record['frames'] as $frame ) {
			$lines[] = $this->clean_line( $frame, true );
		}

		return implode( "\n", $lines );
	}

	/**
	 * Cleans one line in a fixed order, then shortens it.
	 *
	 * @param string $line     Line.
	 * @param bool   $is_frame Whether it is a stack frame.
	 *
	 * @return string
	 */
	public function clean_line( string $line, bool $is_frame ): string {
		// 1. Known secrets.
		foreach ( (array) $this->env['secrets'] as $secret ) {
			if ( '' !== $secret ) {
				$line = str_replace( $secret, '[secret]', $line );
			}
		}

		// 2. Database errors keep the message and the calling functions, never the SQL.
		$for_query = strpos( $line, ' for query ' );
		if ( false !== $for_query && 0 === strpos( $line, 'WordPress database error' ) ) {
			$made_by = strrpos( $line, ' made by ', $for_query );
			$line    = substr( $line, 0, $for_query ) . ( false === $made_by ? '' : substr( $line, $made_by ) );
		}

		// 3. Stack frame arguments.
		if ( $is_frame ) {
			$line = self::strip_frame_args( $line );
		}

		// 4. Paths.
		$line = self::clean_paths( $line, (string) $this->env['abspath'] );

		// 5. Patterns.
		$line = self::clean_patterns( $line );

		// 6. Length.
		return mb_substr( $line, 0, self::LINE_LIMIT );
	}

	/**
	 * Replaces a frame's call arguments with `(...)`.
	 *
	 * @param string $line Frame line.
	 *
	 * @return string
	 */
	private static function strip_frame_args( string $line ): string {
		if ( ! preg_match( '/^(#\d+ (?:\[internal function\]|.*?\(\d+\)): )(.*)$/', $line, $m ) ) {
			return $line;
		}

		$call  = $m[2];
		$open  = strpos( $call, '(' );
		$close = strrpos( $call, ')' );

		if ( false === $open || false === $close || $close < $open ) {
			return $line;
		}

		return $m[1] . substr( $call, 0, $open ) . '(...)' . substr( $call, $close + 1 );
	}

	/**
	 * ABSPATH becomes `./`; other absolute paths keep their last two segments.
	 *
	 * @param string $line    Line.
	 * @param string $abspath ABSPATH.
	 *
	 * @return string
	 */
	public static function clean_paths( string $line, string $abspath ): string {
		$roots = array_unique( array_filter( array( $abspath, (string) realpath( $abspath ) ) ) );
		foreach ( $roots as $root ) {
			$root = rtrim( $root, '/\\' );
			if ( '' !== $root ) {
				$line = str_replace( $root . '/', './', $line );
			}
		}

		$shorten = function ( $m ) {
			$segments = preg_split( '#[/\\\\]+#', trim( $m[0], '/\\' ) );
			$segments = array_values( array_filter( (array) $segments, 'strlen' ) );
			$tail     = array_slice( $segments, -2 );
			return '[path]/' . implode( '/', $tail );
		};

		$line = (string) preg_replace_callback( '#(?<![\w.:/\]])/(?:[^\s/:\'"(),]+/)*[^\s/:\'"(),]+#', $shorten, $line );
		$line = (string) preg_replace_callback( '#\b[A-Za-z]:\\\\(?:[^\s\\\\:\'"(),]+\\\\)*[^\s\\\\:\'"(),]+#', $shorten, $line );

		return $line;
	}

	/**
	 * Removes credentials, personal data and identifiers by pattern.
	 *
	 * @param string $line Line.
	 *
	 * @return string
	 */
	public static function clean_patterns( string $line ): string {
		// URLs lose user info, query string and fragment.
		$line = (string) preg_replace_callback(
			'#\b([a-z][a-z0-9+.-]*://)(?:[^\s/@]*@)?([^\s/?\#]+)([^\s?\#]*)(?:\?[^\s\#]*)?(?:\#\S*)?#i',
			function ( $m ) {
				return $m[1] . $m[2] . $m[3];
			},
			$line
		);

		$line = (string) preg_replace( '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/', '[email]', $line );

		$line = (string) preg_replace( '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]+/i', '$1 [redacted]', $line );

		$line = (string) preg_replace( '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/', '[redacted]', $line );

		$line = (string) preg_replace(
			'/(["\']?)([A-Za-z0-9_.-]*(?:pass|secret|token|auth|key|cookie|session)[A-Za-z0-9_.-]*)\1(\s*[:=]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&}\]]+)/i',
			'$1$2$1$3[redacted]',
			$line
		);

		$line = (string) preg_replace( '/\b(?:sk_live_|rk_live_|ghp_)[A-Za-z0-9]+|\bAKIA[0-9A-Z]{16}\b|\bxox[a-z]-[A-Za-z0-9-]+/', '[redacted]', $line );

		$line = (string) preg_replace( '/\b[0-9a-fA-F]{32,}\b/', '[redacted]', $line );

		$line = (string) preg_replace_callback(
			'#[A-Za-z0-9+/_-]{40,}={0,2}#',
			function ( $m ) {
				$run = $m[0];
				// Relative paths made only of lowercase words are not credentials.
				if ( false !== strpos( $run, '/' ) && preg_match( '#^[a-z0-9_/-]+$#', $run ) ) {
					return $run;
				}
				return '[redacted]';
			},
			$line
		);

		$line = (string) preg_replace( '/\b(?:25[0-5]|2[0-4]\d|1?\d?\d)(?:\.(?:25[0-5]|2[0-4]\d|1?\d?\d)){3}\b/', '[ip]', $line );

		$line = (string) preg_replace_callback(
			'/(?<![0-9A-Za-z:])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![0-9A-Za-z:])/',
			function ( $m ) {
				$candidate = $m[0];
				$colons    = substr_count( $candidate, ':' );
				if ( false !== strpos( $candidate, '::' ) || 7 === $colons ) {
					return filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[ip]' : $candidate;
				}
				return $candidate;
			},
			$line
		);

		$line = (string) preg_replace_callback(
			'/(?<!\d)\d{13,19}(?!\d)/',
			function ( $m ) {
				return self::luhn( $m[0] ) ? '[number]' : $m[0];
			},
			$line
		);

		return $line;
	}

	/**
	 * Luhn check.
	 *
	 * @param string $digits Digits.
	 *
	 * @return bool
	 */
	private static function luhn( string $digits ): bool {
		$sum    = 0;
		$double = false;
		for ( $i = strlen( $digits ) - 1; $i >= 0; $i-- ) {
			$d = (int) $digits[ $i ];
			if ( $double ) {
				$d *= 2;
				if ( $d > 9 ) {
					$d -= 9;
				}
			}
			$sum   += $d;
			$double = ! $double;
		}
		return 0 === $sum % 10;
	}
}
