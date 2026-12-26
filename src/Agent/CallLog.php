<?php
/**
 * The call log of an agent grant, in words.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Endpoint;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows the customer who did what with a grant, and what the site answered.
 * Everything in it can come from the vendor, so every value is escaped here.
 */
final class CallLog {

	/** Rows on one page of the log. */
	const PER_PAGE = 25;

	/** Characters shown of what a call asked for. */
	const MAX_INPUT = 300;

	/** Query arguments that pick a page of a log and of the access list. */
	const QUERY_ARGS = array( 'tl_agent_log', 'tl_agent_log_page', 'tl_agent_list_page' );

	/**
	 * Module.
	 *
	 * @var Agent
	 */
	private $agent;

	/**
	 * Constructor.
	 *
	 * @param Agent $agent Module.
	 */
	public function __construct( Agent $agent ) {
		$this->agent = $agent;
	}

	/**
	 * The log of a grant, closed unless the page was opened for it.
	 *
	 * @param array  $row   Grant row.
	 * @param string $title Name of the grant, for screen readers.
	 *
	 * @return string
	 */
	public function html( array $row, string $title ): string {
		$id      = (string) $row['id'];
		$ledger  = $this->agent->ledger();
		$is_open = self::query_arg( 'tl_agent_log' ) === $id;
		$total   = $ledger->count_lines( $id );
		$page    = self::page_number( $is_open ? self::query_arg( 'tl_agent_log_page' ) : '', $total, self::PER_PAGE );
		$lines   = $ledger->lines( $id, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );

		$html = '<details id="tl-agent-log-' . esc_attr( $id ) . '"' . ( $is_open ? ' open' : '' ) . '><summary>' . esc_html__( 'Call log', 'trustedlogin' ) . self::hidden_text( $title ) . '</summary>';

		$headings = array( __( 'Time', 'trustedlogin' ), __( 'Who', 'trustedlogin' ), __( 'What', 'trustedlogin' ), __( 'Result', 'trustedlogin' ) );

		$html .= '<table class="tl-agent-log"><thead><tr>';
		foreach ( $headings as $heading ) {
			$html .= '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';

		$names = array();
		foreach ( $lines as $line ) {
			$name = self::actor_name( $line );
			if ( '' !== $name ) {
				$names[ $line['run_id'] ] = $name;
			}
		}

		foreach ( $lines as $line ) {
			$html .= '<tr>';
			foreach ( array( esc_html( self::time( (int) $line['created_at'] ) ), esc_html( self::who( $line, $names[ $line['run_id'] ] ?? '' ) ), $this->what_html( $line ), esc_html( $this->result( $line ) ) ) as $i => $cell ) {
				$html .= '<td data-label="' . esc_attr( $headings[ $i ] ) . '">' . $cell . '</td>';
			}
			$html .= '</tr>';
		}

		$html .= '</tbody></table>';
		$args  = array_filter(
			array(
				'tl_agent_list_page' => self::query_arg( 'tl_agent_list_page' ),
				'tl_agent_log'       => $id,
			)
		);
		$html .= self::pager( $page, $total, self::PER_PAGE, 'tl_agent_log_page', $args, 'tl-agent-log-' . $id, $title );

		$denied = (int) $row['denied_count'];
		if ( $denied > 0 ) {
			/* translators: %d: number of requests. */
			$html .= '<p>' . esc_html( sprintf( _n( '%d more refused request was counted and is not listed.', '%d more refused requests were counted and are not listed.', $denied, 'trustedlogin' ), $denied ) ) . '</p>';
		}

		return $html . '</details>';
	}

	/**
	 * Text for screen readers only.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	public static function hidden_text( string $text ): string {
		return '' === $text ? '' : '<span class="screen-reader-text"> ' . esc_html( $text ) . '</span>';
	}

	/**
	 * A query argument of the page.
	 *
	 * @param string $name Name.
	 *
	 * @return string
	 */
	public static function query_arg( string $name ): string {
		return isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Picks what is shown.
	}

	/**
	 * The page to show: the one asked for, or the nearest that exists.
	 *
	 * @param string $asked    Page asked for.
	 * @param int    $total    Rows.
	 * @param int    $per_page Rows on a page.
	 *
	 * @return int
	 */
	public static function page_number( string $asked, int $total, int $per_page ): int {
		return max( 1, min( absint( $asked ), (int) ceil( $total / $per_page ) ) );
	}

	/**
	 * Which rows are shown, and links to newer and older ones. Empty when all
	 * rows fit on one page.
	 *
	 * @param int    $page     Page shown.
	 * @param int    $total    Rows.
	 * @param int    $per_page Rows on a page.
	 * @param string $name     Query argument of the page number.
	 * @param array  $args     Other query arguments.
	 * @param string $anchor   ID of the element the links lead to.
	 * @param string $title    What the rows are about, for screen readers.
	 *
	 * @return string
	 */
	public static function pager( int $page, int $total, int $per_page, string $name, array $args, string $anchor, string $title ): string {
		if ( $total <= $per_page ) {
			return '';
		}

		$base  = remove_query_arg( array_merge( self::QUERY_ARGS, array( 'tl_req', 'tl_sig', Endpoint::REVOKE_SUPPORT_QUERY_PARAM, '_wpnonce' ) ) );
		$links = array();

		if ( $page > 1 ) {
			$links[ $page - 1 ] = __( 'Newer', 'trustedlogin' );
		}
		if ( $page * $per_page < $total ) {
			$links[ $page + 1 ] = __( 'Older', 'trustedlogin' );
		}

		$first = ( $page - 1 ) * $per_page + 1;
		/* translators: 1: number of the first row, 2: number of the last row, 3: number of rows. */
		$html = '<p class="tl-agent-pager"><span>' . esc_html( sprintf( __( '%1$s to %2$s of %3$s', 'trustedlogin' ), number_format_i18n( $first ), number_format_i18n( min( $total, $page * $per_page ) ), number_format_i18n( $total ) ) ) . '</span>';

		foreach ( $links as $number => $text ) {
			$html .= ' <a href="' . esc_url( add_query_arg( array_merge( $args, array( $name => $number ) ), $base ) . '#' . $anchor ) . '">' . esc_html( $text ) . self::hidden_text( $title ) . '</a>';
		}

		return $html . '</p>';
	}

	/**
	 * Date and time with seconds, in the site's format.
	 *
	 * @param int $time Time.
	 *
	 * @return string
	 */
	private static function time( int $time ): string {
		$format = (string) get_option( 'time_format' );

		// `s` is the seconds, and a backslash makes a letter plain text.
		if ( ! preg_match( '/(?<!\\\\)s/', $format ) ) {
			$format = (string) preg_replace( '/(?<!\\\\)i/', 'i:s', $format, 1 );
		}

		return (string) wp_date( get_option( 'date_format' ) . ' ' . $format, $time );
	}

	/**
	 * The name the vendor signed for whoever made a call. Older Connectors
	 * send none.
	 *
	 * @param array $line Event.
	 *
	 * @return string
	 */
	private static function actor_name( array $line ): string {
		$signed = explode( "\n", (string) $line['canonical'] );
		$actor  = json_decode( (string) Codec::b64url_decode( $signed[10] ?? '' ), true );
		$name   = is_array( $actor ) && is_string( $actor['name'] ?? null ) ? $actor['name'] : '';

		return trim( mb_substr( wp_check_invalid_utf8( $name, true ), 0, 100 ) );
	}

	/**
	 * Who did it.
	 *
	 * @param array  $line Event.
	 * @param string $name Name of the bot or the member of the support team, when known.
	 *
	 * @return string
	 */
	private static function who( array $line, string $name ): string {
		$id = (string) $line['actor_id'];

		switch ( $line['actor_type'] ) {
			case 'user':
				$user = get_userdata( (int) $id );

				if ( ! $user ) {
					/* translators: %s: number of a WordPress user who no longer exists. */
					return sprintf( __( 'Deleted user %s', 'trustedlogin' ), $id );
				}

				/* translators: %s: name of a support login. */
				return Agent::is_support_user( $user->ID ) ? sprintf( __( '%s (support login)', 'trustedlogin' ), $user->display_name ) : $user->display_name;

			case 'staff':
				/* translators: %s: name of a person. */
				$known = __( '%s (support team)', 'trustedlogin' );
				/* translators: %s: number of a person. */
				$unknown = __( 'Support team member %s', 'trustedlogin' );
				return sprintf( '' === $name ? $unknown : $known, '' === $name ? $id : $name );

			case 'bot':
				/* translators: %s: name of an automated support agent. */
				$known = __( '%s (bot)', 'trustedlogin' );
				/* translators: %s: ID of an automated support agent. */
				$unknown = __( 'Support bot %s', 'trustedlogin' );
				$bot     = sprintf( '' === $name ? $unknown : $known, '' === $name ? $id : $name );

				return '' === (string) $line['actor_approved_by'] ? $bot
					/* translators: 1: an automated support agent, 2: name of the person at the vendor who approved it. */
					: sprintf( __( '%1$s, approved by %2$s', 'trustedlogin' ), $bot, $line['actor_approved_by'] );

			default:
				return __( 'This site', 'trustedlogin' );
		}
	}

	/**
	 * What happened, and what was asked for.
	 *
	 * @param array $line Event.
	 *
	 * @return string
	 */
	private function what_html( array $line ): string {
		$texts = array(
			'grant'   => __( 'AI agent access allowed', 'trustedlogin' ),
			/* translators: %s: vendor name. */
			'check'   => sprintf( __( '%s checked that this access works', 'trustedlogin' ), (string) $this->agent->config()->get_setting( 'vendor/title', '' ) ),
			'checkin' => __( 'The agent started a run', 'trustedlogin' ),
			'pause'   => __( 'AI agent access paused', 'trustedlogin' ),
			'resume'  => __( 'AI agent access resumed', 'trustedlogin' ),
			'end'     => __( 'AI agent access ended', 'trustedlogin' ),
		);

		$body   = json_decode( (string) $line['body'], true );
		$body   = is_array( $body ) ? $body : array();
		$detail = '';

		if ( 'grant' === $line['kind'] ) {
			$detail = implode( ', ', array_map( array( __CLASS__, 'allowed_text' ), (array) ( $body['operations'] ?? array() ) ) );
		} elseif ( ! isset( $texts[ $line['kind'] ] ) && self::is_shortened( $line ) ) {
			$asked = (string) preg_replace( '/^.*?"input"\s*+:\s*+/s', '', (string) $line['body'] );
			/* translators: 1: start of a long request. 2: size, such as 2 KB. */
			$detail = sprintf( __( 'Asked for: %1$s... This request was long. The log keeps its first %2$s and a checksum of all of it.', 'trustedlogin' ), mb_substr( $asked, 0, self::MAX_INPUT ), size_format( Route::LOGGED_BODY ) );
		} elseif ( ! isset( $texts[ $line['kind'] ] ) && ! empty( $body['input'] ) ) {
			/* translators: %s: names and values that a request held. */
			$detail = sprintf( __( 'Asked for: %s', 'trustedlogin' ), self::input_text( (array) $body['input'] ) );
		}

		$html = esc_html( $texts[ $line['kind'] ] ?? $this->operation_label( (string) $line['operation'] ) );

		return '' === $detail ? $html : $html . ' <div class="tl-agent-log__detail">' . esc_html( $detail ) . '</div>';
	}

	/**
	 * An action the customer allowed, with the names in the database that it reads.
	 *
	 * @param array $operation Action, from the `grant` event.
	 *
	 * @return string
	 */
	private static function allowed_text( array $operation ): string {
		$reads = Screen::reads_short( (array) ( $operation['reads'] ?? array() ) );

		return (string) ( $operation['label'] ?? '' ) . ( '' === $reads ? '' : ' (' . $reads . ')' );
	}

	/**
	 * Whether the log has only the start of a request. The signed text ends
	 * with the SHA-256 of all of it.
	 *
	 * @param array $line Event.
	 *
	 * @return bool
	 */
	private static function is_shortened( array $line ): bool {
		$signed = explode( "\n", (string) $line['canonical'] );

		return isset( $signed[11] ) && hash( 'sha256', (string) $line['body'] ) !== $signed[11];
	}

	/**
	 * An operation's name as on the Grant form.
	 *
	 * @param string $name Operation name.
	 *
	 * @return string
	 */
	public function operation_label( string $name ): string {
		if ( 'end' === $name ) {
			return __( 'End AI agent access', 'trustedlogin' );
		}

		$op = $this->agent->registry()->get( $name );

		return $op ? (string) $op['label'] : $name;
	}

	/**
	 * What a request asked for, on one line.
	 *
	 * @param array $input Input.
	 *
	 * @return string
	 */
	private static function input_text( array $input ): string {
		$parts = array();

		foreach ( $input as $name => $value ) {
			$parts[] = $name . ': ' . ( is_string( $value ) ? $value : wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		}

		$text = implode( ', ', $parts );

		return mb_strlen( $text ) > self::MAX_INPUT ? mb_substr( $text, 0, self::MAX_INPUT ) . '...' : $text;
	}

	/**
	 * How it ended.
	 *
	 * @param array $line Event.
	 *
	 * @return string
	 */
	private function result( array $line ): string {
		$status = (string) $line['result_status'];

		switch ( $line['kind'] ) {
			case 'intent':
				return __( 'Running, or stopped before it finished', 'trustedlogin' );
			case 'outcome':
				if ( 'released' === $status ) {
					/* translators: 1: vendor name, 2: size, such as 2 KB. */
					return sprintf( __( 'Sent to %1$s (%2$s)', 'trustedlogin' ), (string) $this->agent->config()->get_setting( 'vendor/title', '' ), size_format( max( 1, (int) $line['output_bytes'] ) ) );
				}
				/* translators: %s: why nothing was sent. */
				return sprintf( __( 'Nothing sent: %s', 'trustedlogin' ), self::reason_text( (string) preg_replace( '/^withheld:/', '', $status ) ) );
			case 'denied':
				/* translators: %s: why a request was refused. */
				return sprintf( __( 'Refused: %s', 'trustedlogin' ), self::reason_text( $status ) );
			case 'check':
				return __( 'Nothing was read', 'trustedlogin' );
			case 'checkin':
				return __( 'Counted as one support login', 'trustedlogin' );
			case 'pause':
				return self::sentence( self::pause_reason_text( $status ) );
			case 'end':
				return self::sentence( Agent::end_reason_text( $status ) );
			default:
				return '';
		}
	}

	/**
	 * Makes the first letter a capital.
	 *
	 * @param string $text Text.
	 *
	 * @return string
	 */
	private static function sentence( string $text ): string {
		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( mb_substr( $text, 0, 1 ) ) . mb_substr( $text, 1 ) : ucfirst( $text );
	}

	/**
	 * Why access is paused.
	 *
	 * @param string $reason Stored reason.
	 *
	 * @return string
	 */
	public static function pause_reason_text( string $reason ): string {
		$texts = array(
			'customer'   => __( 'paused on this page', 'trustedlogin' ),
			'inactivity' => __( 'no agent activity', 'trustedlogin' ),
			'reclaims'   => __( 'several requests stopped before they finished', 'trustedlogin' ),
		);

		return $texts[ $reason ] ?? $reason;
	}

	/**
	 * Why a request was refused, or why its result was not sent.
	 *
	 * @param string $code Refusal code, or the stored reason.
	 *
	 * @return string
	 */
	public static function reason_text( string $code ): string {
		$no_key    = __( 'this site could not check the signing key of the support team', 'trustedlogin' );
		$bad_reply = __( 'the action did not return what it promised', 'trustedlogin' );
		$no_right  = __( 'the plugin did not allow it', 'trustedlogin' );

		$texts = array(
			'invalid_input'       => __( 'a value in the request was missing or wrong', 'trustedlogin' ),
			'unknown_operation'   => __( 'this site does not offer this action', 'trustedlogin' ),
			'operation_changed'   => __( 'the action has changed since you allowed it', 'trustedlogin' ),
			'actor_not_allowed'   => __( 'you did not allow access for this kind of user', 'trustedlogin' ),
			'not_granted'         => __( 'you did not allow this action', 'trustedlogin' ),
			'paused'              => __( 'access was paused', 'trustedlogin' ),
			'ended'               => __( 'access had ended', 'trustedlogin' ),
			'replay'              => __( 'the same request arrived twice', 'trustedlogin' ),
			'rate_limited'        => __( 'too many requests in one minute', 'trustedlogin' ),
			'busy'                => __( 'the site was busy', 'trustedlogin' ),
			'cap_reached'         => __( 'all allowed calls were used', 'trustedlogin' ),
			'admission_limit'     => __( 'all allowed requests were used', 'trustedlogin' ),
			'not_configured'      => __( 'the site was not ready for agents', 'trustedlogin' ),
			'checkin_failed'      => __( 'TrustedLogin did not confirm the run', 'trustedlogin' ),
			'login_not_confirmed' => __( 'the support team had not confirmed the start of this run yet', 'trustedlogin' ),
			'run_not_held'        => __( 'TrustedLogin had no login waiting for this run', 'trustedlogin' ),
			'keys_unavailable'    => $no_key,
			'key_status'          => $no_key,
			'withheld'            => __( 'a safety check failed', 'trustedlogin' ),
			'deadline'            => __( 'the action took too long', 'trustedlogin' ),
			'stopped'             => __( 'the action stopped before it finished', 'trustedlogin' ),
			'exception'           => __( 'the action failed with an error', 'trustedlogin' ),
			'no_output'           => $bad_reply,
			'invalid_output'      => $bad_reply,
			'withheld_secret'     => __( 'the result held a secret of this site', 'trustedlogin' ),
			'output_too_large'    => __( 'the result was too large', 'trustedlogin' ),
			'guard:sql'           => __( 'the action tried to change the database', 'trustedlogin' ),
			'guard:switch_blog'   => __( 'the action tried to use another site of the network', 'trustedlogin' ),
			'guard:removed'       => __( 'the action turned off a safety check', 'trustedlogin' ),
			'guard:output'        => __( 'the action tried to send text outside its result', 'trustedlogin' ),
			'permission:denied'   => $no_right,
		);

		if ( isset( $texts[ $code ] ) ) {
			return $texts[ $code ];
		}

		if ( 0 === strpos( $code, 'permission:' ) ) {
			return $no_right;
		}

		/* translators: %s: error code of a plugin. */
		return 0 === strpos( $code, 'vendor:' ) ? sprintf( __( 'the action reported an error (%s)', 'trustedlogin' ), substr( $code, 7 ) ) : $code;
	}
}
