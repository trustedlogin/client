<?php
/**
 * The agent REST route.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use WP_REST_Request;
use WP_REST_Response;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * `POST trustedlogin/v1/{ns}/agent`.
 *
 * The signature authenticates the call. Nothing is written before it is
 * verified. After that, admission, charge and release are each a single
 * conditional statement, and every refusal is recorded by the denial recorder.
 */
final class Route {

	const MAX_BODY = 65536;

	/** Bytes of a request that the customer's log keeps. The signed text beside it has the SHA-256 of all of it. */
	const LOGGED_BODY = 2048;

	/** The longest claim about who calls. It is part of the signed text, which the log keeps whole. */
	const MAX_ACTOR = 4096;

	const TIMESTAMP_WINDOW = 60;

	const SLOTS = array( 1, 2 );

	const RECLAIM_AFTER = 600;

	const RECLAIMS_BEFORE_PAUSE = 3;

	const MAX_DENIED_EVENTS = 500;

	const HTTP_STATUS = array(
		'bad_request'         => 400,
		'invalid_input'       => 400,
		'unknown_operation'   => 400,
		'operation_changed'   => 400,
		'unauthorized'        => 401,
		'actor_not_allowed'   => 403,
		'not_granted'         => 403,
		'paused'              => 409,
		'ended'               => 409,
		'replay'              => 409,
		'login_not_confirmed' => 409,
		'run_not_held'        => 409,
		'rate_limited'        => 429,
		'busy'                => 429,
		'cap_reached'         => 429,
		'admission_limit'     => 429,
		'not_configured'      => 503,
		'checkin_failed'      => 503,
		'keys_unavailable'    => 503,
		'withheld'            => 503,
		'deadline'            => 503,
	);

	/**
	 * Module.
	 *
	 * @var Agent
	 */
	private $agent;

	/**
	 * Per-request context.
	 *
	 * @var array
	 */
	private $ctx = array();

	/**
	 * Constructor.
	 *
	 * @param Agent $agent Module.
	 */
	public function __construct( Agent $agent ) {
		$this->agent = $agent;
	}

	/**
	 * Route path inside the REST namespace.
	 *
	 * @return string
	 */
	public function route(): string {
		return '/trustedlogin/v1/' . $this->agent->ns() . '/agent';
	}

	/**
	 * Registers the route.
	 *
	 * @return void
	 */
	public function register(): void {
		register_rest_route(
			'trustedlogin/v1',
			'/' . $this->agent->ns() . '/agent',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * A refusal with a fixed public code and no detail.
	 *
	 * @param string $code Code.
	 *
	 * @return WP_REST_Response
	 */
	private function refuse( string $code ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'ok'   => false,
				'code' => $code,
			),
			self::HTTP_STATUS[ $code ] ?? 400
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * The code for a call on a grant that may have changed since the call
	 * arrived. The vendor gives up a grant after `ended`, so it is used only
	 * when the row says so. A row that can't be read says nothing.
	 *
	 * @param array|null $row  Grant row, read again.
	 * @param string     $code Code when the grant is active.
	 *
	 * @return string
	 */
	private static function code_for( ?array $row, string $code ): string {
		$status = $row ? (string) $row['status'] : '';

		return in_array( $status, array( 'ended', 'paused' ), true ) ? $status : $code;
	}

	/**
	 * A success response.
	 *
	 * @param mixed $result Result.
	 *
	 * @return WP_REST_Response
	 */
	private function success( $result ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'ok'     => true,
				'result' => $result,
			),
			200
		);
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Per-minute limit for admissions and calls.
	 *
	 * @return int
	 */
	private function per_minute(): int {
		/**
		 * Filters agent calls allowed per grant per minute. At most 999.
		 *
		 * @since 1.13.0
		 *
		 * @param int $limit Default 60.
		 */
		return max( 1, min( 999, (int) apply_filters( 'trustedlogin/' . $this->agent->ns() . '/agent/calls_per_minute', 60 ) ) );
	}

	/**
	 * Handles a call.
	 *
	 * @param WP_REST_Request $request Request.
	 *
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ): WP_REST_Response {
		global $wpdb;

		$storage = $this->agent->storage();

		// 1. Request id and preconditions. Nothing is written in steps 1-4.
		$this->ctx = array(
			'request_id'   => Codec::random_id(),
			'admission_id' => '',
			'epoch'        => 0,
			'slot'         => 0,
		);

		if ( ! $storage->ready() || ! $storage->autocommit_on() ) {
			return $this->refuse( 'not_configured' );
		}

		$body = (string) $request->get_body();

		if ( strlen( $body ) > self::MAX_BODY ) {
			return $this->refuse( 'bad_request' );
		}

		$decoded = json_decode( $body );

		if ( ! is_object( $decoded ) || ! isset( $decoded->operation ) || ! is_string( $decoded->operation ) || ! property_exists( $decoded, 'input' ) || ! is_object( $decoded->input ) ) {
			return $this->refuse( 'bad_request' );
		}

		if ( array_diff( array_keys( get_object_vars( $decoded ) ), array( 'operation', 'input' ) ) ) {
			return $this->refuse( 'bad_request' );
		}

		$headers = array();
		foreach ( array( 'grant', 'key', 'timestamp', 'nonce', 'actor', 'op', 'signature' ) as $name ) {
			$value = $request->get_header( 'x_tl_' . $name );
			if ( ! is_string( $value ) || '' === $value ) {
				return $this->refuse( 'bad_request' );
			}
			$headers[ $name ] = $value;
		}

		$operation = $decoded->operation;
		$signature = Codec::b64url_decode( $headers['signature'] );
		$actor_raw = Codec::b64url_decode( $headers['actor'] );
		$actor     = is_string( $actor_raw ) ? json_decode( $actor_raw, true ) : null;

		if ( ! Codec::is_hex( $headers['grant'], 32 )
			|| ! Codec::is_hex( $headers['key'], 16 )
			|| ! Codec::is_hex( $headers['nonce'], 32 )
			|| ! preg_match( '/^\d{1,12}$/', $headers['timestamp'] )
			|| ! preg_match( '/^(end|[a-z0-9-]{1,64})$/', $headers['op'] )
			|| $headers['op'] !== $operation
			|| strlen( $headers['actor'] ) > self::MAX_ACTOR
			|| ! is_string( $signature ) || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature )
			|| ! is_array( $actor ) || ! isset( $actor['type'], $actor['id'], $actor['run'] ) || ! in_array( $actor['type'], array( 'staff', 'bot' ), true )
		) {
			return $this->refuse( 'bad_request' );
		}

		if ( 0 !== get_current_user_id() ) {
			return $this->refuse( 'bad_request' );
		}

		// 2. Immutable grant fields.
		$grant = $this->agent->grants()->get( $headers['grant'] );

		if ( ! $grant ) {
			return $this->refuse( 'unauthorized' );
		}

		// 3. Audience and site, from this site's own state.
		$audience = Codec::site_audience();

		if ( ! hash_equals( (string) $grant['audience'], $audience ) || get_current_blog_id() !== (int) $grant['blog_id'] ) {
			return $this->refuse( 'unauthorized' );
		}

		// 4. Timestamp, then signature against the pinned key.
		$now       = time();
		$timestamp = (int) $headers['timestamp'];

		if ( abs( $now - $timestamp ) > self::TIMESTAMP_WINDOW || ! hash_equals( (string) $grant['key_id'], $headers['key'] ) ) {
			return $this->refuse( 'unauthorized' );
		}

		$canonical = implode(
			"\n",
			array(
				'TL-AGENT-1',
				'POST',
				$audience,
				$this->route(),
				(string) get_current_blog_id(),
				$headers['grant'],
				$headers['key'],
				$headers['timestamp'],
				$headers['nonce'],
				$operation,
				$headers['actor'],
				hash( 'sha256', $body ),
			)
		);

		$key_pub = hex2bin( (string) $grant['key_pub'] );

		if ( ! is_string( $key_pub ) || SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES !== strlen( $key_pub ) || ! sodium_crypto_sign_verify_detached( $signature, $canonical, $key_pub ) ) {
			return $this->refuse( 'unauthorized' );
		}

		// The vendor signed this request, so from here on every refusal is recorded.
		$this->ctx = array_merge(
			$this->ctx,
			array(
				'grant_id'  => $grant['id'],
				'nonce_key' => $headers['key'] . ':' . $headers['nonce'],
				'operation' => $operation,
				'actor'     => $actor,
				'actor_b64' => $headers['actor'],
				'canonical' => $canonical,
				'signature' => $headers['signature'],
				'key_id'    => $headers['key'],
				'body'      => $body,
			)
		);

		// 5. Key status. A refresh happens only after a valid signature.
		$list = $this->agent->keys()->for_call( $now );

		if ( is_string( $list ) ) {
			return $this->deny( $list );
		}

		$key_status = Keys::status( $list, (string) $grant['key_id'], (string) $grant['key_pub'] );

		if ( 'revoked' === $key_status || 'missing' === $key_status ) {
			$this->agent->grants()->end( $grant['id'], 'vendor key revoked', '', array(), $this->ctx['request_id'] );
			return $this->deny( self::code_for( $this->agent->grants()->get( $grant['id'] ), 'busy' ) );
		}

		if ( ! in_array( $key_status, array( 'active', 'retired' ), true ) ) {
			// A status that only a newer SDK knows. The grant stays, because it can also be one that passes.
			return $this->deny( 'keys_unavailable' );
		}

		$this->agent->maintain_on_request();

		// 6. Vendor end skips admission.
		if ( 'end' === $operation ) {
			return $this->vendor_end();
		}

		// Support access can have ended while nothing ran that ends the grant.
		if ( ! $this->agent->check_support_login( (string) $grant['support_id'] ) ) {
			return $this->deny( self::code_for( $this->agent->grants()->get( $grant['id'] ), 'busy' ) );
		}

		$response = $this->admit( $grant, $now );

		if ( $response instanceof WP_REST_Response ) {
			return $response;
		}

		register_shutdown_function( array( $this, 'shutdown' ), $this->ctx );

		if ( 'check' === $operation ) {
			return $this->check( $grant );
		}

		// 7. Operation check.
		$op  = $this->agent->registry()->get( $operation );
		$map = json_decode( (string) $grant['operations'], true );
		$map = is_array( $map ) ? $map : array();

		$code = '';
		if ( ! array_key_exists( $operation, $map ) ) {
			$code = $op ? 'not_granted' : 'unknown_operation';
		} elseif ( ! $op ) {
			$code = 'unknown_operation';
		} elseif ( ! hash_equals( (string) $map[ $operation ], $op['hash'] ) ) {
			$code = 'operation_changed';
		} elseif ( ! self::is_actor_allowed( $grant, $actor ) ) {
			$code = 'actor_not_allowed';
		}

		$input = null;
		if ( '' === $code ) {
			$input = Registry::prepare_input( $op, json_decode( (string) wp_json_encode( $decoded->input ), true ) );
			if ( is_wp_error( $input ) ) {
				$code = 'invalid_input';
			}
		}

		if ( '' !== $code ) {
			$this->abort_admission();
			return $this->deny( $code );
		}

		// 7a. Slot, and whether the grant has calls left. A run that finds
		// neither does nothing here, so it does not check in.
		$slot = $this->claim_slot( $grant['id'], $now );

		if ( 0 === $slot ) {
			$this->abort_admission();
			return $this->deny( 'busy' );
		}

		$this->ctx['slot'] = $slot;

		if ( (int) $grant['call_count'] >= (int) $grant['call_cap'] ) {
			$this->abort_admission();
			return $this->deny( self::code_for( $this->agent->grants()->get( $grant['id'] ), 'cap_reached' ) );
		}

		// 8. Run check-in. The first call of each run on a grant made with
		// support access that can go ahead checks the run in with the
		// TrustedLogin service, so the service counts it as one support login.
		// Until that succeeds, the run's calls are refused.
		$checkin = $this->agent->check_in_run( $grant, $actor );

		if ( '' !== $checkin ) {
			$this->abort_admission();
			return $this->deny( $checkin );
		}

		if ( time() > $now ) {
			// The operation keeps its full deadline after waiting on the service.
			$wpdb->query( $wpdb->prepare( "UPDATE {$storage->table( 'admissions' )} SET deadline_at = %d WHERE id = %s AND state = 'running'", time() + $this->deadline_for( $operation ), $this->ctx['admission_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
		}

		// 9. Charge, once, in one statement.
		$minute = (int) floor( $now / 60 );
		$limit  = $this->per_minute();

		$suppress = $wpdb->suppress_errors( true );
		$charged  = $wpdb->query( $wpdb->prepare( $storage->charge_sql(), $minute, $minute, $now, $slot, $this->ctx['admission_id'], $minute, $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Single-statement conditional write on agent tables; prepared here.
		$wpdb->suppress_errors( $suppress );

		if ( 2 !== $charged ) {
			$after = $this->agent->grants()->get( $grant['id'] );
			$code  = 'rate_limited';

			if ( $after && (int) $after['call_count'] >= (int) $after['call_cap'] ) {
				$code = 'cap_reached';
			} elseif ( false === $charged || ! $after || (int) $after['epoch'] !== $this->ctx['epoch'] ) {
				// The database cancelled the charge, or the grant was paused and resumed.
				$code = 'busy';
			}

			$this->abort_admission();
			return $this->deny( self::code_for( $after, $code ) );
		}

		// 10. Intent event. Without it the operation does not run.
		$intent = $this->agent->ledger()->write(
			$grant['id'],
			'intent',
			'intent:' . $this->ctx['admission_id'],
			$this->event_fields()
		);

		if ( ! $intent ) {
			$this->abort_admission();
			$this->deny( 'not_configured' );
			return $this->refuse( 'not_configured' );
		}

		// 11. Guarded work.
		$grant_view = new Grant( $grant, $actor );
		$outcome    = $this->agent->run_operation( $op, $grant_view, $input );

		// 12. Release.
		$status = $this->release( $grant['id'], $outcome );

		// 13. Outcome event, written after the release decision.
		$this->write_outcome( $status['result_status'], $status['released'] ? $outcome['json'] : null );

		// When the calls are used up, the last charged call to finish ends the
		// grant, after its own release, so no call loses its result.
		$this->agent->grants()->end_at_cap( $grant['id'], $this->ctx['request_id'] );

		// 14. Free the slot.
		$this->free_slot();

		if ( $status['released'] ) {
			return $this->success( $outcome['value'] );
		}

		return $this->refuse( $status['code'] );
	}

	/**
	 * Step 6: counts the admission against both budgets, then inserts the
	 * admission row, which consumes the nonce.
	 *
	 * @param array $grant Grant row.
	 * @param int   $now   Time.
	 *
	 * @return WP_REST_Response|null A refusal, or null when admitted.
	 */
	private function admit( array $grant, int $now ): ?WP_REST_Response {
		global $wpdb;

		$storage = $this->agent->storage();
		$grants  = $storage->table( 'grants' );
		$adm     = $storage->table( 'admissions' );
		$minute  = (int) floor( $now / 60 );
		$limit   = $this->per_minute();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Single-statement conditional writes on agent tables.
		$suppress = $wpdb->suppress_errors( true );
		$counted  = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$grants} SET adm_count = adm_count + 1, adm_slot = IF( FLOOR( adm_slot / 1000 ) = %d, adm_slot + 1, %d * 1000 + 1 ) WHERE id = %s AND status = 'active' AND expires_at > %d AND ( last_activity_at = 0 OR last_activity_at > %d - inactivity_seconds ) AND blog_id = %d AND adm_count < adm_cap AND ( FLOOR( adm_slot / 1000 ) <> %d OR MOD( adm_slot, 1000 ) < %d )",
				$minute,
				$minute,
				$grant['id'],
				$now,
				$now,
				get_current_blog_id(),
				$minute,
				$limit
			)
		);
		$wpdb->suppress_errors( $suppress );

		if ( false === $counted ) {
			return $this->deny( 'busy' );
		}

		if ( 1 !== $counted ) {
			return $this->deny( $this->reservation_refusal( $grant['id'], $now ) );
		}

		$this->ctx['admission_id'] = Codec::random_id();

		$deadline = $now + $this->deadline_for( $this->ctx['operation'] );

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$adm} (id, grant_id, nonce_key, epoch, operation, admitted_at, deadline_at, charged, state) SELECT %s, g.id, %s, g.epoch, %s, %d, %d, 0, 'running' FROM {$grants} g WHERE g.id = %s AND g.status = 'active'",
				$this->ctx['admission_id'],
				$this->ctx['nonce_key'],
				$this->ctx['operation'],
				$now,
				$deadline,
				$grant['id']
			)
		);
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		if ( 1 !== $inserted ) {
			// After a lost connection wpdb sends a statement again, so the row can be this request's own.
			$is_own = $this->abort_admission();

			$this->ctx['admission_id'] = '';

			if ( ! $is_own && 0 === strpos( $error, 'Duplicate entry' ) ) {
				return $this->deny( 'replay' );
			}

			return $this->deny( self::code_for( $this->agent->grants()->get( $grant['id'] ), 'busy' ) );
		}

		$this->ctx['epoch'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT epoch FROM {$adm} WHERE id = %s", $this->ctx['admission_id'] ) );
		// phpcs:enable

		return null;
	}

	/**
	 * Deadline in seconds for an operation; unknown operations get the default.
	 *
	 * @param string $operation Name.
	 *
	 * @return int
	 */
	private function deadline_for( string $operation ): int {
		$op = $this->agent->registry()->get( $operation );

		return $op ? (int) $op['deadline_seconds'] : 10;
	}

	/**
	 * Works out why the reservation changed nothing, and applies the matching
	 * state change.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $now      Time.
	 *
	 * @return string Code.
	 */
	private function reservation_refusal( string $grant_id, int $now ): string {
		$grants = $this->agent->grants();
		$row    = $grants->get( $grant_id );

		if ( ! $row || 'active' !== $row['status'] ) {
			return self::code_for( $row, 'busy' );
		}

		if ( (int) $row['expires_at'] <= $now ) {
			$grants->end( $grant_id, 'expired', 'expires_at <= %d', array( $now ), $this->ctx['request_id'] );
			return self::code_for( $grants->get( $grant_id ), 'busy' );
		}

		$used_at = (int) $row['last_activity_at'];

		if ( $used_at && $used_at <= $now - (int) $row['inactivity_seconds'] ) {
			$grants->pause( $grant_id, 'inactivity', 'last_activity_at > 0 AND last_activity_at <= %d', array( $now - (int) $row['inactivity_seconds'] ), $this->ctx['request_id'] );
			return 'paused';
		}

		if ( (int) $row['adm_count'] >= (int) $row['adm_cap'] ) {
			$grants->end( $grant_id, 'admission limit', 'adm_count >= adm_cap', array(), $this->ctx['request_id'] );
			return 'admission_limit';
		}

		return 'rate_limited';
	}

	/**
	 * Step 8: claims a free slot, or reclaims one whose holder is older than
	 * 10 minutes. The third reclaim in a grant pauses it.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $now      Time.
	 *
	 * @return int Slot number, or 0.
	 */
	private function claim_slot( string $grant_id, int $now ): int {
		global $wpdb;

		$storage = $this->agent->storage();
		$slots   = $storage->table( 'slots' );
		$adm     = $storage->table( 'admissions' );
		$grants  = $storage->table( 'grants' );
		$me      = $this->ctx['admission_id'];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Single-statement conditional writes on agent tables.
		foreach ( self::SLOTS as $slot ) {
			if ( 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$slots} SET holder = %s, claimed_at = %d WHERE grant_id = %s AND slot = %d AND holder = ''", $me, $now, $grant_id, $slot ) ) ) {
				return $slot;
			}
		}

		$stale = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.slot, s.holder FROM {$slots} s LEFT JOIN {$adm} a ON a.id = s.holder WHERE s.grant_id = %s AND s.holder <> '' AND ( a.id IS NULL OR a.admitted_at < %d )",
				$grant_id,
				$now - self::RECLAIM_AFTER
			),
			ARRAY_A
		);

		foreach ( (array) $stale as $row ) {
			$taken = $wpdb->query( $wpdb->prepare( "UPDATE {$slots} SET holder = %s, claimed_at = %d WHERE grant_id = %s AND slot = %d AND holder = %s", $me, $now, $grant_id, (int) $row['slot'], $row['holder'] ) );

			if ( 1 !== $taken ) {
				continue;
			}

			$wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET reclaim_count = reclaim_count + 1 WHERE id = %s", $grant_id ) );

			$this->agent->grants()->pause( $grant_id, 'reclaims', 'reclaim_count >= %d', array( self::RECLAIMS_BEFORE_PAUSE ), $this->ctx['request_id'] );

			return (int) $row['slot'];
		}
		// phpcs:enable

		return 0;
	}

	/**
	 * Step 12: the release decision.
	 *
	 * @param string $grant_id Grant.
	 * @param array  $outcome  From Agent::run_operation().
	 *
	 * @return array{released: bool, code: string, result_status: string}
	 */
	private function release( string $grant_id, array $outcome ): array {
		global $wpdb;

		$storage = $this->agent->storage();
		$grants  = $storage->table( 'grants' );
		$adm     = $storage->table( 'admissions' );
		$slots   = $storage->table( 'slots' );
		$now     = time();
		$aid     = $this->ctx['admission_id'];

		$released = false;
		$reason   = '';

		if ( empty( $outcome['ok'] ) ) {
			$reason = (string) $outcome['error'];
		} else {
			$list  = $this->agent->keys()->cached();
			$grant = $this->agent->grants()->get( $grant_id );

			if ( ! Keys::trusted( $list, $now ) || ! $grant || ! in_array( Keys::status( $list, (string) $grant['key_id'], (string) $grant['key_pub'] ), array( 'active', 'retired' ), true ) ) {
				$reason = 'key_status';
			} else {
				$statement = $wpdb->prepare(
					"UPDATE {$adm} a JOIN {$grants} g ON g.id = a.grant_id JOIN {$slots} s ON s.grant_id = a.grant_id AND s.holder = a.id SET a.state = 'released' WHERE a.id = %s AND a.state = 'running' AND a.charged = 1 AND g.status = 'active' AND g.epoch = a.epoch AND g.expires_at > %d AND g.last_activity_at > %d - g.inactivity_seconds AND a.deadline_at > %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names from $wpdb->prefix.
					$aid,
					$now,
					$now,
					$now
				);

				$suppress = $wpdb->suppress_errors( true );
				$changed  = $wpdb->query( $statement ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Release decision; prepared above.

				if ( false === $changed ) {
					// Safe to send twice: it changes only a call that is still running.
					$changed = $wpdb->query( $statement ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Release decision; prepared above.
				}
				$wpdb->suppress_errors( $suppress );

				$released = ( 1 === $changed );
				$reason   = $released ? '' : 'release_refused';
			}
		}

		if ( $released ) {
			return array(
				'released'      => true,
				'code'          => '',
				'result_status' => 'released',
			);
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$adm} SET state = 'withheld' WHERE id = %s AND state = 'running'", $aid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		$row      = $this->agent->grants()->get( $grant_id );
		$deadline = (int) $wpdb->get_var( $wpdb->prepare( "SELECT deadline_at FROM {$adm} WHERE id = %s", $aid ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		$code = self::code_for( $row, $deadline && $deadline <= $now ? 'deadline' : 'withheld' );

		if ( 'release_refused' === $reason ) {
			$reason = $code;
		}

		return array(
			'released'      => false,
			'code'          => $code,
			'result_status' => 'withheld:' . $reason,
		);
	}

	/**
	 * Vendor `end`: intent event, then the End statement.
	 *
	 * @return WP_REST_Response
	 */
	private function vendor_end(): WP_REST_Response {
		$grant_id = $this->ctx['grant_id'];

		$this->agent->ledger()->write( $grant_id, 'intent', 'intent:end', $this->event_fields() );

		$ended = $this->agent->grants()->end( $grant_id, 'vendor end', '', array(), $this->ctx['request_id'] );

		if ( ! $ended ) {
			return $this->deny( self::code_for( $this->agent->grants()->get( $grant_id ), 'busy' ) );
		}

		return $this->success( array( 'ended' => true ) );
	}

	/**
	 * Vendor `check`: says that this site knows the grant and that the caller
	 * may use it. The vendor asks before it counts a run. Nothing of the
	 * vendor's runs on this site, and it is no call of the agent: it uses none
	 * of the allowed calls, and the time without use goes on.
	 *
	 * @param array $grant Grant row.
	 *
	 * @return WP_REST_Response
	 */
	private function check( array $grant ): WP_REST_Response {
		$this->abort_admission();

		if ( ! self::is_actor_allowed( $grant, $this->ctx['actor'] ) ) {
			return $this->deny( 'actor_not_allowed' );
		}

		$is_logged = $this->agent->ledger()->write( $grant['id'], 'check', 'check:' . $this->ctx['admission_id'], $this->event_fields() );

		return $is_logged ? $this->success( new \stdClass() ) : $this->refuse( 'not_configured' );
	}

	/**
	 * Whether the customer allowed access for this kind of caller.
	 *
	 * @param array $grant Grant row.
	 * @param array $actor Actor claim.
	 *
	 * @return bool
	 */
	private static function is_actor_allowed( array $grant, array $actor ): bool {
		return in_array( (string) $grant['actor_policy'], array( 'any', $actor['type'] ), true );
	}

	/**
	 * Records how the current admission ended.
	 *
	 * @param string      $result_status Result.
	 * @param string|null $json          Released output, or null when nothing was released.
	 *
	 * @return void
	 */
	private function write_outcome( string $result_status, ?string $json = null ): void {
		$this->agent->ledger()->write(
			$this->ctx['grant_id'],
			'outcome',
			'outcome:' . $this->ctx['admission_id'],
			array_merge(
				$this->event_fields(),
				array(
					'canonical'     => '',
					'body'          => '',
					'signature'     => '',
					'result_status' => $result_status,
					'output_bytes'  => strlen( (string) $json ),
					'output_hash'   => null === $json ? '' : hash( 'sha256', $json ),
				)
			)
		);
	}

	/**
	 * Fields recorded on intent and denied events.
	 *
	 * @return array
	 */
	private function event_fields(): array {
		return array(
			'request_id'        => $this->ctx['request_id'],
			'nonce_key'         => $this->ctx['nonce_key'],
			'admission_id'      => $this->ctx['admission_id'],
			'operation'         => $this->ctx['operation'],
			'actor_type'        => (string) $this->ctx['actor']['type'],
			'actor_id'          => (string) $this->ctx['actor']['id'],
			'run_id'            => (string) $this->ctx['actor']['run'],
			'actor_approved_by' => self::approved_by( $this->ctx['actor'] ),
			'canonical'         => $this->ctx['canonical'],
			'signature'         => $this->ctx['signature'],
			'key_id'            => $this->ctx['key_id'],
			// Ends with a whole character.
			'body'              => strlen( $this->ctx['body'] ) > self::LOGGED_BODY ? wp_check_invalid_utf8( substr( $this->ctx['body'], 0, self::LOGGED_BODY ), true ) : $this->ctx['body'],
		);
	}

	/**
	 * The vendor person who approved a bot, from its actor claim: at most
	 * 100 characters of valid UTF-8, or empty. Claims without it are accepted.
	 *
	 * @param array $actor Actor claim.
	 *
	 * @return string
	 */
	public static function approved_by( array $actor ): string {
		if ( ! isset( $actor['approved_by'] ) || ! is_string( $actor['approved_by'] ) ) {
			return '';
		}

		return mb_substr( wp_check_invalid_utf8( $actor['approved_by'], true ), 0, 100 );
	}

	/**
	 * The denial recorder. Records up to 500 denied events per
	 * grant and counts the rest.
	 *
	 * @param string $code Refusal code.
	 *
	 * @return WP_REST_Response
	 */
	private function deny( string $code ): WP_REST_Response {
		global $wpdb;

		$grants = $this->agent->storage()->table( 'grants' );
		$id     = $this->ctx['grant_id'];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Single-statement conditional writes on agent tables.
		$slot = $wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET denied_logged = denied_logged + 1 WHERE id = %s AND denied_logged < %d", $id, self::MAX_DENIED_EVENTS ) );

		if ( 1 === $slot ) {
			$this->agent->ledger()->write(
				$id,
				'denied',
				'denied:' . $this->ctx['request_id'],
				array_merge( $this->event_fields(), array( 'result_status' => $code ) )
			);
		} else {
			$wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET denied_count = denied_count + 1 WHERE id = %s", $id ) );
		}
		// phpcs:enable

		return $this->refuse( $code );
	}

	/**
	 * Marks the current admission aborted, if it is still running, and frees
	 * its slot.
	 *
	 * @return bool Whether it was still running.
	 */
	private function abort_admission(): bool {
		global $wpdb;

		$adm = $this->agent->storage()->table( 'admissions' );

		$aborted = $wpdb->query( $wpdb->prepare( "UPDATE {$adm} SET state = 'aborted' WHERE id = %s AND state = 'running'", $this->ctx['admission_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
		$this->free_slot();

		return 1 === $aborted;
	}

	/**
	 * Frees the current slot, fenced by holder.
	 *
	 * @return void
	 */
	private function free_slot(): void {
		global $wpdb;

		if ( '' === $this->ctx['admission_id'] ) {
			return;
		}

		$slots = $this->agent->storage()->table( 'slots' );
		$wpdb->query( $wpdb->prepare( "UPDATE {$slots} SET holder = '' WHERE grant_id = %s AND holder = %s", $this->ctx['grant_id'], $this->ctx['admission_id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * At the end of the request, aborts an admission that is still
	 * running and frees its slot. That happens when PHP stopped in the middle
	 * of the call. Some builds of PHP 7.2 to 8.0 skip this when memory is used
	 * up. claim_slot() then takes the slot back after 10 minutes.
	 *
	 * @param array $ctx Context of the admitted call.
	 *
	 * @return void
	 */
	public function shutdown( array $ctx ): void {
		$this->agent->guard()->stop();

		$this->ctx = $ctx;

		if ( $this->abort_admission() ) {
			$this->write_outcome( 'withheld:stopped' );
		}
	}
}
