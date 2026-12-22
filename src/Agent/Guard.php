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
 * switches. It catches mistakes in registered read operations; it does not
 * stop file writes, object cache writes, raw sockets or direct mysqli use.
 *
 * It ends with the operation, also when the operation ends the request: PHP
 * skips `finally` after exit() and fatal errors, so the guard stops itself
 * before any other plugin's work on the `shutdown` action.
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
	 * Turns the guard on.
	 *
	 * @return void
	 */
	public function start(): void {
		$this->active  = true;
		$this->refused = array();

		add_filter( 'query', array( $this, 'filter_query' ), PHP_INT_MAX );
		add_filter( 'pre_http_request', array( $this, 'refuse_http' ), PHP_INT_MAX, 3 );
		add_filter( 'pre_wp_mail', array( $this, 'refuse_mail' ), PHP_INT_MAX );
		add_action( 'switch_blog', array( $this, 'refuse_switch' ), PHP_INT_MAX );
		add_action( 'shutdown', array( $this, 'stop' ), PHP_INT_MIN );
	}

	/**
	 * Turns the guard off. Does nothing when it is off.
	 *
	 * @return void
	 */
	public function stop(): void {
		if ( ! $this->active ) {
			return;
		}

		$this->active = false;

		remove_filter( 'query', array( $this, 'filter_query' ), PHP_INT_MAX );
		remove_filter( 'pre_http_request', array( $this, 'refuse_http' ), PHP_INT_MAX );
		remove_filter( 'pre_wp_mail', array( $this, 'refuse_mail' ), PHP_INT_MAX );
		remove_action( 'switch_blog', array( $this, 'refuse_switch' ), PHP_INT_MAX );
		remove_action( 'shutdown', array( $this, 'stop' ), PHP_INT_MIN );
	}

	/**
	 * What was refused while the guard was on.
	 *
	 * @return string[]
	 */
	public function refused(): array {
		return $this->refused;
	}

	/**
	 * Whether SQL was refused. HTTP and mail refusals do not fail a call.
	 *
	 * @return bool
	 */
	public function refused_sql(): bool {
		return in_array( 'sql', $this->refused, true );
	}

	/**
	 * Blocks every statement that is not a plain read.
	 *
	 * @param string $query SQL.
	 *
	 * @return string The query, or an empty string, which wpdb does not run.
	 */
	public function filter_query( $query ) {
		if ( self::is_read( (string) $query ) ) {
			return $query;
		}

		$this->refused[] = 'sql';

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
		$rest = $sql;

		// Leading comments and whitespace.
		while ( true ) {
			$rest = ltrim( $rest );
			if ( 0 === strpos( $rest, '/*' ) ) {
				$end = strpos( $rest, '*/', 2 );
				if ( false === $end ) {
					return false;
				}
				$rest = substr( $rest, $end + 2 );
				continue;
			}
			if ( 0 === strpos( $rest, '-- ' ) || 0 === strpos( $rest, '#' ) ) {
				$end = strpos( $rest, "\n" );
				if ( false === $end ) {
					return false;
				}
				$rest = substr( $rest, $end + 1 );
				continue;
			}
			break;
		}

		if ( ! preg_match( '/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\b/i', $rest ) ) {
			return false;
		}

		$unquoted = self::strip_quoted( $rest );

		if ( null === $unquoted || false !== strpos( $unquoted, ';' ) ) {
			return false;
		}

		if ( preg_match( '/\bINTO\s+(OUTFILE|DUMPFILE)\b|\bFOR\s+UPDATE\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $unquoted ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Removes quoted strings and identifiers. Null when a quote is unclosed.
	 *
	 * @param string $sql SQL.
	 *
	 * @return string|null
	 */
	private static function strip_quoted( string $sql ): ?string {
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
	 * Aborts the operation when it switches site.
	 *
	 * @throws GuardException Always.
	 *
	 * @return void
	 */
	public function refuse_switch(): void {
		$this->refused[] = 'switch_blog';

		throw new GuardException( 'switch_blog' );
	}
}
