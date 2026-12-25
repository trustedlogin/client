<?php
/**
 * Read-only guard around operation code.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * While started, refuses SQL other than reads, outbound HTTP, mail, and site
 * switches, and throws away everything the operation prints. It catches
 * mistakes in registered read operations; it does not stop file writes,
 * object cache writes, raw sockets or direct mysqli use.
 *
 * It ends with the operation, also when the operation ends the request: PHP
 * skips `finally` after exit() and fatal errors, so the guard stops itself
 * before any other plugin's work on the `shutdown` action. It comes back for
 * each function that the operation itself added to that action.
 */
final class Guard {

	/**
	 * Whether the guard is on.
	 *
	 * @var bool
	 */
	private $active = false;

	/**
	 * What the guard refused, in order.
	 *
	 * @var string[]
	 */
	private $refused = array();

	/**
	 * How many site switches were open when the guard started.
	 *
	 * @var int
	 */
	private $switches = 0;

	/**
	 * How many output buffers were open when the guard started.
	 *
	 * @var int
	 */
	private $buffers = 0;

	/**
	 * Functions that were on the `shutdown` action when the guard started, by
	 * priority.
	 *
	 * @var array<int, array>
	 */
	private $shutdown = array();

	/**
	 * Turns the guard on.
	 *
	 * @return void
	 */
	public function start(): void {
		$this->refused = array();
		$this->turn_on();
	}

	/**
	 * Adds the filters and opens the buffer.
	 *
	 * @return void
	 */
	private function turn_on(): void {
		$this->active   = true;
		$this->shutdown = self::shutdown_functions();
		$this->switches = self::open_switches();
		$this->buffers  = ob_get_level();

		// The callback answers for this buffer also when PHP stops and sends what is left in it.
		ob_start( array( $this, 'throw_away' ) );

		add_filter( 'query', array( $this, 'filter_query' ), PHP_INT_MAX );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), PHP_INT_MAX, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'refuse_mail' ), PHP_INT_MAX );
		add_action( 'switch_blog', array( $this, 'refuse_switch' ), PHP_INT_MAX, 2 );
		add_action( 'shutdown', array( $this, 'stop' ), PHP_INT_MIN );
	}

	/**
	 * Turns the guard off, goes back to the site it started on and throws
	 * away the output. Does nothing when the guard is off.
	 *
	 * @return void
	 */
	public function stop(): void {
		if ( ! $this->active ) {
			return;
		}

		$this->active = false;

		$is_whole = PHP_INT_MAX === has_filter( 'query', array( $this, 'filter_query' ) )
			&& PHP_INT_MAX === has_filter( 'pre_http_request', array( $this, 'refuse_http' ) )
			&& PHP_INT_MAX === has_filter( 'pre_wp_mail', array( $this, 'refuse_mail' ) )
			&& PHP_INT_MAX === has_action( 'switch_blog', array( $this, 'refuse_switch' ) );

		if ( ! $is_whole ) {
			// Nobody can say what the operation did without them.
			$this->refused[] = 'removed';
		}

		$this->guard_shutdown();

		remove_filter( 'query', array( $this, 'filter_query' ), PHP_INT_MAX );
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), PHP_INT_MAX );
		remove_filter( 'pre_wp_mail', array( $this, 'refuse_mail' ), PHP_INT_MAX );
		remove_action( 'switch_blog', array( $this, 'refuse_switch' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( $this, 'stop' ), PHP_INT_MIN );

		while ( self::open_switches() > $this->switches ) {
			restore_current_blog();
		}

		while ( ob_get_level() > $this->buffers && ob_end_clean() ) {
			continue;
		}
	}

	/**
	 * The functions on the `shutdown` action, by priority.
	 *
	 * @return array<int, array>
	 */
	private static function shutdown_functions(): array {
		$hook = $GLOBALS['wp_filter']['shutdown'] ?? null;

		return $hook instanceof \WP_Hook ? $hook->callbacks : array();
	}

	/**
	 * Puts the guard around what the operation left for the end of the
	 * request. What was on the `shutdown` action before it stays as it is.
	 *
	 * @return void
	 */
	private function guard_shutdown(): void {
		foreach ( self::shutdown_functions() as $priority => $callbacks ) {
			foreach ( array_diff_key( $callbacks, $this->shutdown[ $priority ] ?? array() ) as $id => $callback ) {
				$function = $callback['function'];

				if ( array( $this, 'stop' ) === $function ) {
					continue;
				}

				$GLOBALS['wp_filter']['shutdown']->callbacks[ $priority ][ $id ]['function'] = function ( ...$args ) use ( $function ) {
					$this->turn_on();

					try {
						return call_user_func_array( $function, $args );
					} catch ( GuardException $e ) {
						return null;
					} finally {
						$this->stop();
					}
				};
			}
		}
	}

	/**
	 * Empties the guard's output buffer. When the operation ends the buffer,
	 * text it prints afterwards is sent, also when it opens a new one.
	 *
	 * @param string $text Text.
	 * @param int    $what What PHP does with the buffer.
	 *
	 * @return string
	 */
	public function throw_away( $text, $what ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Output callback signature.
		if ( $this->active && ( $what & PHP_OUTPUT_HANDLER_FINAL ) ) {
			$this->refused[] = 'output';
		}

		return '';
	}

	/**
	 * How many site switches are open on a network.
	 *
	 * @return int
	 */
	private static function open_switches(): int {
		return count( $GLOBALS['_wp_switched_stack'] ?? array() );
	}

	/**
	 * The first refusal that fails the call, or an empty string. The call
	 * fails also when the operation went on after the refusal. HTTP and mail
	 * refusals do not fail a call.
	 *
	 * @return string `sql`, `switch_blog`, `output`, `removed` or empty.
	 */
	public function failure(): string {
		$failures = array_diff( $this->refused, array( 'http', 'mail' ) );

		return $failures ? reset( $failures ) : '';
	}

	/**
	 * Everything the guard refused.
	 *
	 * @return string[] `sql`, `switch_blog`, `output`, `removed`, `http` or `mail`, each once.
	 */
	public function refused(): array {
		return array_values( array_unique( $this->refused ) );
	}

	/**
	 * Blocks every statement that is not a plain read. Blocking a write to a
	 * transient does not fail the call: WordPress deletes a transient that is
	 * over when code reads it, and code that reads one often stores it again.
	 * A query that another filter emptied does not run either, so it says
	 * nothing about the operation. {@see SiteHealth} empties the writes of
	 * other plugins.
	 *
	 * @param string $query SQL.
	 *
	 * @return string The query, or an empty string, which wpdb does not run.
	 */
	public function filter_query( $query ) {
		$query = (string) $query;

		if ( '' === $query || self::is_read( $query ) ) {
			return $query;
		}

		if ( ! self::is_transient_write( $query ) ) {
			$this->refused[] = 'sql';
		}

		return '';
	}

	/**
	 * Whether SQL is a single read statement.
	 *
	 * @param string $sql SQL.
	 *
	 * @return bool
	 */
	public static function is_read( string $sql ): bool {
		$code = self::strip_text( $sql );

		if ( null === $code ) {
			return false;
		}

		$code = (string) preg_replace( '/;\s*$/', '', $code );

		if ( false !== strpos( $code, ';' ) || ! preg_match( '/^[\s(]*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $code ) ) {
			return false;
		}

		return ! preg_match( '/^\s*(EXPLAIN|DESCRIBE|DESC)\s+ANALYZE\b|\bINTO\s+(OUTFILE|DUMPFILE)\b|\bFOR\s+(UPDATE|SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $code );
	}

	/**
	 * Whether SQL is a write to one transient, as WordPress sends it.
	 *
	 * @param string $sql SQL.
	 *
	 * @return bool
	 */
	private static function is_transient_write( string $sql ): bool {
		global $wpdb;

		$tables = preg_quote( $wpdb->options, '/' );
		if ( is_multisite() ) {
			$tables .= '|' . preg_quote( $wpdb->sitemeta, '/' );
		}

		$name = "'_(?:site_)?transient_";

		return (bool) preg_match( "/^(?:DELETE FROM|INSERT INTO) `(?:{$tables})` [^']*{$name}/", $sql )
			|| (bool) preg_match( "/^UPDATE `(?:{$tables})` SET .* WHERE [^']*{$name}[^']*'[^']*$/s", $sql );
	}

	/**
	 * Replaces quoted strings, quoted names and comments with a space. Null
	 * when one is not closed, or when a comment holds code that MySQL or
	 * MariaDB runs.
	 *
	 * @param string $sql SQL.
	 *
	 * @return string|null
	 */
	private static function strip_text( string $sql ): ?string {
		$out    = '';
		$length = strlen( $sql );
		$quote  = '';

		for ( $i = 0; $i < $length; $i++ ) {
			$char = $sql[ $i ];

			if ( '' === $quote ) {
				if ( "'" === $char || '"' === $char || '`' === $char ) {
					$quote = $char;
					$out  .= ' ';
					continue;
				}

				if ( '/' === $char && '/*' === substr( $sql, $i, 2 ) ) {
					$end = strpos( $sql, '*/', $i + 2 );
					if ( false === $end || preg_match( '~\G/\*M?!~', $sql, $match, 0, $i ) ) {
						return null;
					}
					$out .= ' ';
					$i    = $end + 1;
					continue;
				}

				if ( '#' === $char || ( '-' === $char && preg_match( '/\G--[\x00-\x20]/', $sql, $match, 0, $i ) ) ) {
					$out .= ' ';
					$i   += strcspn( $sql, "\n", $i );
					continue;
				}

				$out .= $char;
				continue;
			}

			if ( '\\' === $char && '`' !== $quote ) {
				++$i;
				continue;
			}

			if ( $char === $quote ) {
				if ( $i + 1 < $length && $sql[ $i + 1 ] === $quote ) {
					++$i;
					continue;
				}
				$quote = '';
			}
		}

		return '' === $quote ? $out : null;
	}

	/**
	 * Refuses outbound HTTP.
	 *
	 * @param mixed  $preempt Prior value.
	 * @param array  $args    Request args.
	 * @param string $url     URL.
	 *
	 * @return \WP_Error
	 */
	public function refuse_http( $preempt, $args = array(), $url = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- Filter signature.
		$this->refused[] = 'http';

		return new \WP_Error( 'trustedlogin_agent_no_http', 'Outbound requests are not allowed during an agent operation.' );
	}

	/**
	 * Refuses mail.
	 *
	 * @return bool
	 */
	public function refuse_mail() {
		$this->refused[] = 'mail';

		return false;
	}

	/**
	 * Aborts the operation when it switches to another site.
	 *
	 * @param int $new_blog_id  Site it switches to.
	 * @param int $prev_blog_id Site it is on.
	 *
	 * @throws GuardException When the sites differ.
	 *
	 * @return void
	 */
	public function refuse_switch( $new_blog_id, $prev_blog_id ): void {
		// WordPress also switches to the site it is on, for example to read its name.
		if ( (int) $new_blog_id === (int) $prev_blog_id ) {
			return;
		}

		$this->refused[] = 'switch_blog';

		throw new GuardException( 'switch_blog' );
	}
}
