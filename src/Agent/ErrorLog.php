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
 * has {@see LogCleaner} clean each of them.
 */
final class ErrorLog {

	const TAIL_BYTES = 524288;

	const OUTPUT_LIMIT = 65536;

	/**
	 * Lines kept of the stack trace of one error.
	 */
	const FRAME_LIMIT = 30;

	/**
	 * Seconds after which no more errors are cleaned. The operation has 10.
	 */
	const TIME_LIMIT = 5;

	const LEVELS = array(
		'PHP Fatal error'          => 'fatal',
		'PHP Parse error'          => 'parse',
		'PHP Warning'              => 'warning',
		'PHP Notice'               => 'notice',
		'PHP Deprecated'           => 'deprecated',
		'WordPress database error' => 'database',
	);

	/**
	 * Settings.
	 *
	 * @var array
	 */
	private $env;

	/**
	 * Whether a file belongs to this site, by path.
	 *
	 * @var bool[]
	 */
	private $files = array();

	/**
	 * Constructor.
	 *
	 * @param array $env {
	 *     Settings that decide which file is read.
	 *
	 *     @type mixed        $wp_debug_log  Value of WP_DEBUG_LOG, or null when undefined.
	 *     @type string|false $ini_cfg       php.ini error_log (get_cfg_var).
	 *     @type string|false $ini_runtime   Runtime error_log (ini_get).
	 *     @type string[]     $secrets       Values to remove wherever they appear.
	 *     @type string[]     $names         Values to remove as whole words.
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
			Secrets::for_log() + array(
				'wp_debug_log'   => defined( 'WP_DEBUG_LOG' ) ? WP_DEBUG_LOG : null,
				'ini_cfg'        => get_cfg_var( 'error_log' ),
				'ini_runtime'    => ini_get( 'error_log' ),
				'abspath'        => ABSPATH,
				'content_dir'    => WP_CONTENT_DIR,
				'forbidden_dirs' => array( WP_PLUGIN_DIR, WPMU_PLUGIN_DIR, get_theme_root() ),
				'wp_config'      => $wp_config,
			)
		);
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
				'available'      => array( 'type' => 'boolean' ),
				'reason'         => array(
					'type' => 'string',
					'enum' => array( 'log_unavailable' ),
				),
				'source'         => array(
					'type' => 'string',
					'enum' => array( 'wp_debug_log', 'php_ini' ),
				),
				'truncated'      => array( 'type' => 'boolean' ),
				'lines_scanned'  => array( 'type' => 'integer' ),
				'lines_left_out' => array( 'type' => 'integer' ),
				'entries'        => array(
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
	 * @return array{path: string, source: string, is_shared: bool}|null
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

		// Any other file, such as one that a wp-config.php copied to each site names, can hold errors of other sites.
		// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir refusals must not print warnings.
		$is_debug_log = @realpath( rtrim( (string) $this->env['content_dir'], '/' ) . '/debug.log' ) === $real;
		$is_php_ini   = is_string( $this->env['ini_cfg'] ) && @realpath( $this->env['ini_cfg'] ) === $real;
		// phpcs:enable

		return array(
			'path'      => $real,
			'source'    => $chosen['source'],
			'is_shared' => ! $is_debug_log || $is_php_ini,
		);
	}

	/**
	 * Runs the operation.
	 *
	 * @param array $input   Validated input.
	 * @param int   $now     Current time.
	 * @param float $seconds Time to clean errors in.
	 *
	 * @return array
	 */
	public function read( array $input, int $now, float $seconds = self::TIME_LIMIT ): array {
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

		$lines   = '' === $block['text'] ? array() : explode( "\n", $block['text'] );
		$found   = $this->parse( $lines, $now - $since * 60, $file['is_shared'] );
		$stop_at = microtime( true ) + $seconds;

		// When all lines that were read are recent, there are more recent ones before them.
		$truncated = $block['is_part'] && ! $found['has_old'];

		$cleaner = new LogCleaner( (string) $this->env['abspath'], (string) $this->env['content_dir'], (array) $this->env['secrets'], (array) $this->env['names'] );
		$cleaned = array();
		$merged  = array();

		// The newest first, so that running out of time costs the oldest.
		foreach ( array_reverse( $found['records'] ) as $record ) {
			$time = $record['time'];
			unset( $record['time'] );
			$id = (string) wp_json_encode( $record );

			if ( ! array_key_exists( $id, $cleaned ) ) {
				if ( microtime( true ) >= $stop_at ) {
					$truncated = true;
					break;
				}

				$cleaned[ $id ] = self::clean( $cleaner, $record );
			}

			$message = $cleaned[ $id ];

			if ( null === $message ) {
				$truncated = true;
				continue;
			}

			if ( '' !== $contains && false === stripos( $message, $contains ) ) {
				continue;
			}

			$key = $record['prefix'] . "\0" . $message;

			if ( isset( $merged[ $key ] ) ) {
				++$merged[ $key ]['count'];
				$merged[ $key ]['time'] = max( $merged[ $key ]['time'], $time );
				continue;
			}

			$merged[ $key ] = array(
				'time'    => $time,
				'level'   => self::LEVELS[ $record['prefix'] ],
				'message' => $message,
				'count'   => 1,
			);
		}

		$entries = array_values( $merged );
		$times   = array_column( $entries, 'time' );
		$order   = array_keys( $entries );

		array_multisort( $times, SORT_DESC, $order, $entries );

		$kept  = array();
		$bytes = 200;
		foreach ( $entries as $entry ) {
			$size = strlen( (string) wp_json_encode( $entry ) ) + 1;

			// An entry that does not fit leaves room for smaller ones.
			if ( count( $kept ) >= $max_entries || $bytes + $size > self::OUTPUT_LIMIT ) {
				$truncated = true;
				continue;
			}

			$bytes += $size;
			$kept[] = $entry;
		}

		return array(
			'available'      => true,
			'source'         => $file['source'],
			'truncated'      => $truncated,
			'lines_scanned'  => count( $lines ),
			'lines_left_out' => $found['left_out'],
			'entries'        => $kept,
		);
	}

	/**
	 * Reads at most the last 512 KB once, drops the first partial line, and
	 * removes control characters.
	 *
	 * @param string $path File.
	 *
	 * @return array{text: string, is_part: bool}|null
	 */
	private function tail( string $path ): ?array {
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

		$block = str_replace( "\t", ' ', $block );
		$block = preg_replace( '/[\x00-\x09\x0B-\x1F\x7F]/', '', $block );

		if ( null === $block ) {
			return null;
		}

		return array(
			'text'    => rtrim( $block, "\n" ),
			'is_part' => $offset > 0,
		);
	}

	/**
	 * Groups lines into errors. PHP writes a time only before the first line
	 * of a message, so every line up to the next time belongs to it. Of those
	 * lines only the stack trace of a fatal error, the file and line number,
	 * and the functions that ran a query are used.
	 *
	 * @param string[] $lines     Lines.
	 * @param int      $cutoff    Oldest time kept.
	 * @param bool     $is_shared Whether other sites can write to the log.
	 *
	 * @return array{records: array[], left_out: int, has_old: bool}
	 */
	private function parse( array $lines, int $cutoff, bool $is_shared ): array {
		$found = array();
		$old   = false;
		$last  = null;

		$pattern = '/^\[(\d{2}-[A-Za-z]{3}-\d{4} \d{2}:\d{2}:\d{2}) ([^\]]+)\] (?:(PHP Fatal error|PHP Parse error|PHP Warning|PHP Notice|PHP Deprecated|WordPress database error):?\s*)?/';

		foreach ( $lines as $line ) {
			// Broken text would make every pattern fail.
			if ( ! preg_match( '//u', $line ) ) {
				$line = (string) preg_replace( '/[\x80-\xFF]/', '?', $line );
			}

			if ( preg_match( $pattern, $line, $m ) ) {
				$time = self::parse_time( $m[1], $m[2] );
				$last = null;

				if ( null !== $time && $time < $cutoff ) {
					$old = true;
				} elseif ( null !== $time && isset( $m[3] ) ) {
					$found[] = array(
						'time'    => $time,
						'prefix'  => $m[3],
						'is_cut'  => false,
						'callers' => '',
						'frames'  => array(),
						'dropped' => 0,
					) + LogCleaner::split_location( substr( $line, strlen( $m[0] ) ) );
					$last    = count( $found ) - 1;
				}
				continue;
			}

			$line = trim( $line );

			if ( null !== $last && '' !== $line ) {
				$this->add_line( $found[ $last ], $line, $is_shared );
			}
		}

		$records = $found;

		if ( $is_shared ) {
			$records = array_filter(
				$found,
				function ( $record ) {
					return $this->is_file_of_site( $record['path'] );
				}
			);
		}

		return array(
			'records'  => $records,
			'left_out' => count( $found ) - count( $records ),
			'has_old'  => $old,
		);
	}

	/**
	 * Adds a further line of a message to its error.
	 *
	 * @param array  $record    Error.
	 * @param string $line      Line.
	 * @param bool   $is_shared Whether other sites can write to the log.
	 *
	 * @return void
	 */
	private function add_line( array &$record, string $line, bool $is_shared ): void {
		$is_fatal = 'PHP Fatal error' === $record['prefix'];

		if ( $is_fatal && ( 'Stack trace:' === $line || preg_match( '/^#\d+ /', $line ) ) ) {
			if ( count( $record['frames'] ) > self::FRAME_LIMIT ) {
				++$record['dropped'];
			} elseif ( ! $is_shared || ! preg_match( '/^#\d+ (.+?)\(\d+\): /', $line, $m ) || $this->is_file_of_site( $m[1] ) ) {
				$record['frames'][] = $line;
			}
			return;
		}

		if ( 'WordPress database error' === $record['prefix'] ) {
			$record['is_cut']  = true;
			$record['callers'] = LogCleaner::callers( $line );
			return;
		}

		$location = LogCleaner::split_location( $line );

		if ( $is_fatal && '' !== $location['path'] && 0 === strpos( $line, 'Next ' ) && count( $record['frames'] ) < 2 * self::FRAME_LIMIT ) {
			// The exception that was thrown because of the first one.
			$record['frames'][] = $location;
		} elseif ( '' === $record['path'] && '' !== $location['path'] ) {
			$record['is_cut'] = true;
			$record['path']   = $location['path'];
			$record['line']   = $location['line'];
		}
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
	 * Whether a file belongs to this site and not to another site on the
	 * server, which can be in a folder of this one.
	 *
	 * @param string $path Path as PHP wrote it.
	 *
	 * @return bool
	 */
	private function is_file_of_site( string $path ): bool {
		if ( isset( $this->files[ $path ] ) ) {
			return $this->files[ $path ];
		}

		$real_path = static function ( $path ) {
			// An open_basedir refusal must not print a warning.
			return str_replace( '\\', '/', (string) @realpath( $path ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		};

		$root    = $real_path( (string) $this->env['abspath'] );
		$file    = $real_path( (string) preg_replace( '/\(\d+\) : eval\(\)\'d code$/D', '', $path ) );
		$is_ours = '' !== $root && '' !== $path && dirname( $file ) === $root;

		foreach ( array( $root . '/wp-admin', $root . '/wp-includes', $real_path( (string) $this->env['content_dir'] ) ) as $folder ) {
			if ( '' === $root || '' === $path || '' === $folder || 0 !== strpos( $file, $folder . '/' ) ) {
				continue;
			}

			$is_ours = true;

			for ( $parent = dirname( $file ); $parent !== $folder; $parent = dirname( $parent ) ) {
				if ( file_exists( $parent . '/wp-config.php' ) || file_exists( $parent . '/wp-load.php' ) ) {
					$is_ours = false;
				}
			}
		}

		$this->files[ $path ] = $is_ours;

		return $is_ours;
	}

	/**
	 * Cleans an error into its message.
	 *
	 * @param LogCleaner $cleaner Cleaner.
	 * @param array      $record  Error.
	 *
	 * @return string|null Null when it can't be cleaned.
	 */
	private static function clean( LogCleaner $cleaner, array $record ): ?string {
		$lines = array( $cleaner->message( $record['prefix'] . ': ', $record['text'], $record['path'], $record['line'], 'WordPress database error' === $record['prefix'], $record['is_cut'], $record['callers'] ) );

		foreach ( $record['frames'] as $frame ) {
			$lines[] = is_array( $frame ) ? $cleaner->message( '', $frame['text'], $frame['path'], $frame['line'], false, false ) : $cleaner->frame( $frame );
		}

		if ( null === $lines[0] ) {
			return null;
		}

		if ( $record['dropped'] > 0 ) {
			$lines[] = "[{$record['dropped']} more frames]";
		}

		return implode( "\n", array_filter( $lines, 'is_string' ) );
	}
}
