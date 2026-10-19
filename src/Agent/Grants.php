<?php
/**
 * Grant rows and their state changes.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every state change is one conditional UPDATE that also increments the
 * epoch. `ended` is terminal: no statement moves a grant out of it.
 */
final class Grants {

	const DEFAULT_CALL_CAP = 5000;

	const ADMISSION_HEADROOM = 1000;

	const MAX_LIFETIME = 7 * DAY_IN_SECONDS;

	/**
	 * Storage.
	 *
	 * @var Storage
	 */
	private $storage;

	/**
	 * Ledger.
	 *
	 * @var Ledger
	 */
	private $ledger;

	/**
	 * Constructor.
	 *
	 * @param Storage $storage Storage.
	 * @param Ledger  $ledger  Ledger.
	 */
	public function __construct( Storage $storage, Ledger $ledger ) {
		$this->storage = $storage;
		$this->ledger  = $ledger;
	}

	/**
	 * Grants table name.
	 *
	 * @return string
	 */
	private function table(): string {
		return $this->storage->table( 'grants' );
	}

	/**
	 * Reads a grant row.
	 *
	 * @param string $id Grant id.
	 *
	 * @return array|null
	 */
	public function get( string $id ): ?array {
		global $wpdb;

		if ( ! Codec::is_hex( $id, 32 ) ) {
			return null;
		}

		$table = $this->table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %s", $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Lists grants, newest first.
	 *
	 * @param int $limit Rows.
	 *
	 * @return array[]
	 */
	public function all( int $limit = 50 ): array {
		global $wpdb;

		$table = $this->table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE blog_id = %d ORDER BY created_at DESC LIMIT %d", get_current_blog_id(), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * Whether a request id was already used on this site.
	 *
	 * @param string $request_id Request id.
	 *
	 * @return bool
	 */
	public function request_used( string $request_id ): bool {
		global $wpdb;

		$table = $this->table();

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE request_id = %s", $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * Creates a grant, its two slots and its `grant` event.
	 *
	 * @param array $args {
	 *     Grant fields.
	 *
	 *     @type string $request_id         From the signed link.
	 *     @type string $run_ref            From the signed link.
	 *     @type string $reference          From the signed link.
	 *     @type string $actor_policy       bot, staff or any.
	 *     @type array  $operations         Name => hash.
	 *     @type string $key_id             Pinned key id.
	 *     @type string $key_pub            Pinned key, hex.
	 *     @type int    $duration_seconds   Length.
	 *     @type int    $inactivity_seconds Inactivity limit.
	 *     @type int    $created_by         User id.
	 *     @type int    $call_cap           Optional.
	 * }
	 *
	 * @return array|WP_Error The grant row.
	 */
	public function mint( array $args ) {
		global $wpdb;

		$now      = time();
		$id       = Codec::random_id();
		$call_cap = isset( $args['call_cap'] ) ? max( 1, (int) $args['call_cap'] ) : self::DEFAULT_CALL_CAP;
		$duration = max( HOUR_IN_SECONDS, min( self::MAX_LIFETIME, (int) $args['duration_seconds'] ) );
		$idle     = max( 15 * MINUTE_IN_SECONDS, min( 4 * HOUR_IN_SECONDS, (int) $args['inactivity_seconds'] ) );

		$row = array(
			'id'                 => $id,
			'request_id'         => (string) $args['request_id'],
			'status'             => 'active',
			'epoch'              => 1,
			'end_reason'         => '',
			'blog_id'            => get_current_blog_id(),
			'audience'           => Codec::site_audience(),
			'created_by'         => (int) $args['created_by'],
			'created_at'         => $now,
			'expires_at'         => $now + $duration,
			'inactivity_seconds' => $idle,
			'last_activity_at'   => $now,
			'operations'         => (string) wp_json_encode( (object) $args['operations'] ),
			'actor_policy'       => (string) $args['actor_policy'],
			'key_id'             => (string) $args['key_id'],
			'key_pub'            => (string) $args['key_pub'],
			'adm_count'          => 0,
			'adm_cap'            => $call_cap + self::ADMISSION_HEADROOM,
			'adm_slot'           => 0,
			'call_count'         => 0,
			'call_cap'           => $call_cap,
			'rate_slot'          => 0,
			'reclaim_count'      => 0,
			'denied_logged'      => 0,
			'denied_count'       => 0,
			'reference'          => substr( (string) $args['reference'], 0, 191 ),
			'run_ref'            => (string) $args['run_ref'],
			'ended_at'           => 0,
			'end_reported'       => 0,
		);

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $this->table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Agent table.
		$wpdb->suppress_errors( $suppress );

		if ( 1 !== $inserted ) {
			return new WP_Error( 'request_used', __( 'This access request has already been used on this site.', 'trustedlogin' ) );
		}

		foreach ( array( 1, 2 ) as $slot ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Agent table.
				$this->storage->table( 'slots' ),
				array(
					'grant_id'   => $id,
					'slot'       => $slot,
					'holder'     => '',
					'claimed_at' => 0,
				)
			);
		}

		$this->ledger->write(
			$id,
			'grant',
			'grant',
			array(
				'request_id'    => (string) $args['request_id'],
				'key_id'        => (string) $args['key_id'],
				'actor_type'    => (string) $args['actor_policy'],
				'run_id'        => (string) $args['run_ref'],
				'body'          => (string) $row['operations'],
				'result_status' => 'granted',
			)
		);

		return $row;
	}

	/**
	 * Ends a grant. Writes the `end` event when this call changed the row.
	 *
	 * @param string $id         Grant.
	 * @param string $reason     End reason.
	 * @param string $condition  Extra SQL condition, prepared with $cond_args.
	 * @param array  $cond_args  Arguments for $condition.
	 * @param string $request_id Request recorded on the event.
	 *
	 * @return bool Whether this call ended the grant.
	 */
	public function end( string $id, string $reason, string $condition = '', array $cond_args = array(), string $request_id = '' ): bool {
		global $wpdb;

		$table = $this->table();
		$now   = time();
		$sql   = "UPDATE {$table} SET status = 'ended', epoch = epoch + 1, end_reason = %s, ended_at = %d WHERE id = %s AND status IN ('active','paused')" . ( '' !== $condition ? ' AND ' . $condition : '' );

		$changed = $wpdb->query( $wpdb->prepare( $sql, array_merge( array( substr( $reason, 0, 64 ), $now, $id ), $cond_args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Conditional state change; prepared here.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->ledger->write(
			$id,
			'end',
			'end',
			array(
				'request_id'    => $request_id,
				'result_status' => substr( $reason, 0, 64 ),
			)
		);

		return true;
	}

	/**
	 * Pauses an active grant.
	 *
	 * @param string $id         Grant.
	 * @param string $reason     inactivity, customer or reclaims.
	 * @param string $condition  Extra SQL condition.
	 * @param array  $cond_args  Arguments for $condition.
	 * @param string $request_id Request recorded on the event.
	 *
	 * @return bool
	 */
	public function pause( string $id, string $reason, string $condition = '', array $cond_args = array(), string $request_id = '' ): bool {
		global $wpdb;

		$table = $this->table();
		$sql   = "UPDATE {$table} SET status = 'paused', epoch = epoch + 1 WHERE id = %s AND status = 'active'" . ( '' !== $condition ? ' AND ' . $condition : '' );

		$changed = $wpdb->query( $wpdb->prepare( $sql, array_merge( array( $id ), $cond_args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Conditional state change; prepared here.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->write_epoch_event( $id, 'pause', $reason, $request_id );

		return true;
	}

	/**
	 * Resumes a paused grant before its expiry.
	 *
	 * @param string $id Grant.
	 *
	 * @return bool
	 */
	public function resume( string $id ): bool {
		global $wpdb;

		$table = $this->table();
		$now   = time();

		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'active', epoch = epoch + 1, last_activity_at = %d WHERE id = %s AND status = 'paused' AND expires_at > %d", $now, $id, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Conditional state change.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->write_epoch_event( $id, 'resume', 'customer', '' );

		return true;
	}

	/**
	 * Extends a grant by its original length, never past 7 days from creation.
	 *
	 * @param string $id Grant.
	 *
	 * @return int|false New expiry, or false.
	 */
	public function extend( string $id ) {
		global $wpdb;

		$row = $this->get( $id );

		if ( ! $row || 'ended' === $row['status'] ) {
			return false;
		}

		$length     = max( HOUR_IN_SECONDS, (int) $row['expires_at'] - (int) $row['created_at'] );
		$new_expiry = min( (int) $row['created_at'] + self::MAX_LIFETIME, max( time(), (int) $row['expires_at'] ) + $length );

		if ( $new_expiry <= (int) $row['expires_at'] ) {
			return false;
		}

		$table   = $this->table();
		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET expires_at = %d WHERE id = %s AND status IN ('active','paused') AND expires_at < %d AND created_at + %d >= %d", $new_expiry, $id, $new_expiry, self::MAX_LIFETIME, $new_expiry ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Conditional change.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->ledger->write( $id, 'extend', 'extend:' . $new_expiry, array( 'result_status' => (string) $new_expiry ) );

		return $new_expiry;
	}

	/**
	 * Writes a pause or resume event keyed by the epoch the change produced.
	 *
	 * @param string $id         Grant.
	 * @param string $kind       pause or resume.
	 * @param string $reason     Reason.
	 * @param string $request_id Request.
	 *
	 * @return void
	 */
	private function write_epoch_event( string $id, string $kind, string $reason, string $request_id ): void {
		$row   = $this->get( $id );
		$epoch = $row ? (int) $row['epoch'] : 0;

		$this->ledger->write(
			$id,
			$kind,
			$kind . ':' . $epoch,
			array(
				'request_id'    => $request_id,
				'result_status' => $reason,
			)
		);
	}

	/**
	 * Ends overdue grants and grants whose calls are used up with no call
	 * still running, and gives ended grants without an `end` event one.
	 *
	 * @param int $limit Grants per pass.
	 *
	 * @return void
	 */
	public function reconcile( int $limit = 50 ): void {
		global $wpdb;

		$table  = $this->table();
		$events = $this->storage->table( 'events' );
		$adm    = $this->storage->table( 'admissions' );
		$now    = time();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent tables.
		$overdue = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE status IN ('active','paused') AND expires_at <= %d LIMIT %d", $now, $limit ) );

		foreach ( $overdue as $id ) {
			$this->end( $id, 'expired', 'expires_at <= %d', array( $now ) );
		}

		// A grant whose last call was charged by a worker that never finished.
		$capped = $wpdb->get_col( $wpdb->prepare( "SELECT g.id FROM {$table} g WHERE g.status IN ('active','paused') AND g.call_count >= g.call_cap AND NOT EXISTS ( SELECT 1 FROM {$adm} a WHERE a.grant_id = g.id AND a.state = 'running' ) LIMIT %d", $limit ) );

		foreach ( $capped as $id ) {
			$this->end( $id, 'call cap', 'call_count >= call_cap' );
		}

		$missing = $wpdb->get_col( $wpdb->prepare( "SELECT g.id FROM {$table} g LEFT JOIN {$events} e ON e.grant_id = g.id AND e.dedupe_key = 'end' WHERE g.status = 'ended' AND e.id IS NULL LIMIT %d", $limit ) );
		// phpcs:enable

		foreach ( $missing as $id ) {
			$row = $this->get( $id );
			$this->ledger->write(
				$id,
				'end',
				'end',
				array(
					'result_status' => $row ? (string) $row['end_reason'] : '',
					'created_at'    => $row && (int) $row['ended_at'] ? (int) $row['ended_at'] : $now,
				)
			);
		}
	}

	/**
	 * Ended grants whose end notice has not been reported.
	 *
	 * @param int $limit Rows.
	 *
	 * @return array[]
	 */
	public function unreported( int $limit = 50 ): array {
		global $wpdb;

		$table = $this->table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, end_reason, call_count, ended_at FROM {$table} WHERE status = 'ended' AND end_reported = 0 LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}
}
