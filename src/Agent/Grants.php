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

	const MIN_INACTIVITY = HOUR_IN_SECONDS;

	const MAX_INACTIVITY = 3 * DAY_IN_SECONDS;

	/**
	 * The longest a grant can last.
	 */
	const MAX_SECONDS = 72 * HOUR_IN_SECONDS;

	const DEFAULT_INACTIVITY = DAY_IN_SECONDS;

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
	 * Lists grants: open ones first, then the newest.
	 *
	 * @param int $limit  Rows.
	 * @param int $offset Rows to skip.
	 *
	 * @return array[]
	 */
	public function all( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;

		$table = $this->table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE blog_id = %d ORDER BY status = 'ended', created_at DESC, id LIMIT %d OFFSET %d", get_current_blog_id(), $limit, $offset ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * How many agent grants this site has on record.
	 *
	 * @return int
	 */
	public function count_all(): int {
		global $wpdb;

		$table = $this->table();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE blog_id = %d", get_current_blog_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * How many agent grants are open on this site.
	 *
	 * @return int
	 */
	public function count_open(): int {
		global $wpdb;

		$table = $this->table();

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status IN ('active','paused') AND expires_at > %d AND blog_id = %d", time(), get_current_blog_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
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

		// The first grant creates the tables.
		if ( ! $this->storage->installed() ) {
			return false;
		}

		$table = $this->table();

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE request_id = %s", $request_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * Creates a grant, its two slots and its `grant` event, or none of them.
	 *
	 * @param array $args {
	 *     Grant fields.
	 *
	 *     @type string $request_id         From a signed request link; empty for a grant made with support access.
	 *     @type string $run_ref            From a signed request link; empty for a grant made with support access.
	 *     @type string $support_id         Identifier of the support login this grant lives with, or empty.
	 *     @type string $reference          From the signed link.
	 *     @type string $actor_policy       bot, staff or any.
	 *     @type array  $operations         Name => hash.
	 *     @type array  $record             What the customer agreed to, for the `grant` event.
	 *     @type string $key_id             Pinned key id.
	 *     @type string $key_pub            Pinned key, hex.
	 *     @type int    $expires_at         Expiry time.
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
		$expires  = min( (int) $args['expires_at'], $now + self::MAX_SECONDS );
		$idle     = max( self::MIN_INACTIVITY, min( self::MAX_INACTIVITY, (int) $args['inactivity_seconds'] ) );

		if ( $expires <= $now ) {
			return new WP_Error( 'expired', __( 'Agent access would already be over.', 'trustedlogin' ) );
		}

		$request_id = (string) ( $args['request_id'] ?? '' );
		$run_ref    = (string) ( $args['run_ref'] ?? '' );

		$row = array(
			'id'                 => $id,
			'request_id'         => '' === $request_id ? null : $request_id,
			'support_id'         => (string) ( $args['support_id'] ?? '' ),
			'status'             => 'active',
			'epoch'              => 1,
			'end_reason'         => '',
			'blog_id'            => get_current_blog_id(),
			'audience'           => Codec::site_audience(),
			'created_by'         => (int) $args['created_by'],
			'created_at'         => $now,
			'expires_at'         => $expires,
			'inactivity_seconds' => $idle,
			// The inactivity limit counts from the first charged call. 0 means there was none.
			'last_activity_at'   => 0,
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
			'run_ref'            => '' === $run_ref ? null : $run_ref,
			'ended_at'           => 0,
			'end_emailed'        => 0,
			// The vendor asked for a grant from a link, and knows the run that uses it.
			'agent_code'         => '' === $request_id ? Codec::random_code() : '',
		);

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $this->table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Agent table.
		$wpdb->suppress_errors( $suppress );

		if ( 1 !== $inserted ) {
			return '' !== $request_id && $this->request_used( $request_id )
				? new WP_Error( 'request_used', __( 'This access request has already been used on this site.', 'trustedlogin' ) )
				: self::not_saved();
		}

		$slots    = $this->storage->table( 'slots' );
		$is_saved = 2 === $wpdb->query( $wpdb->prepare( "INSERT INTO {$slots} (grant_id, slot, holder, claimed_at) VALUES (%s, 1, '', 0), (%s, 2, '', 0)", $id, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		$is_saved = $is_saved && $this->ledger->write(
			$id,
			'grant',
			'grant',
			array_merge(
				self::person( (int) $args['created_by'] ),
				array(
					'request_id'    => $request_id,
					'key_id'        => (string) $args['key_id'],
					'run_id'        => $run_ref,
					'body'          => (string) wp_json_encode( $args['record'] ?? array() ),
					'result_status' => 'granted',
				)
			)
		);

		if ( ! $is_saved ) {
			// Nobody has seen this grant. Without its slots no call could run, and without the event the log would not say what the customer agreed to.
			$wpdb->delete( $this->table(), array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Agent table.
			$wpdb->delete( $slots, array( 'grant_id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Agent table.

			return self::not_saved();
		}

		return $row;
	}

	/**
	 * Ends a grant and forgets its agent code. Writes the `end` event when this
	 * call changed the row.
	 *
	 * @param string $id         Grant.
	 * @param string $reason     End reason.
	 * @param string $condition  Extra SQL condition, prepared with $cond_args.
	 * @param array  $cond_args  Arguments for $condition.
	 * @param string $request_id Request recorded on the event.
	 * @param int    $user_id    WordPress user who ended it, recorded on the event. 0 when no person did.
	 *
	 * @return bool Whether this call ended the grant.
	 */
	public function end( string $id, string $reason, string $condition = '', array $cond_args = array(), string $request_id = '', int $user_id = 0 ): bool {
		global $wpdb;

		$table = $this->table();
		$now   = time();
		$clear = $this->storage->schema_is_older() ? '' : ", agent_code = ''";
		$sql   = "UPDATE {$table} SET status = 'ended', epoch = epoch + 1, end_reason = %s, ended_at = %d{$clear} WHERE id = %s AND status IN ('active','paused')" . ( '' !== $condition ? ' AND ' . $condition : '' );

		$changed = $wpdb->query( $wpdb->prepare( $sql, array_merge( array( substr( $reason, 0, 64 ), $now, $id ), $cond_args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Conditional state change; prepared here.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->ledger->write(
			$id,
			'end',
			'end',
			array_merge(
				self::person( $user_id ),
				array(
					'request_id'    => $request_id,
					'result_status' => substr( $reason, 0, 64 ),
				)
			)
		);

		return true;
	}

	/**
	 * The error for a grant that the database did not save.
	 *
	 * @return WP_Error
	 */
	private static function not_saved(): WP_Error {
		return new WP_Error( 'not_saved', __( 'This site could not save the access. Try again in a few minutes.', 'trustedlogin' ) );
	}

	/**
	 * Event fields for something a WordPress user did on this site.
	 *
	 * @param int $user_id User, or 0.
	 *
	 * @return array
	 */
	private static function person( int $user_id ): array {
		return $user_id ? array(
			'actor_type' => 'user',
			'actor_id'   => (string) $user_id,
		) : array();
	}

	/**
	 * Ends every open grant on this site.
	 *
	 * @param string $reason  End reason.
	 * @param int    $user_id WordPress user who ended them, or 0.
	 *
	 * @return bool Whether none is open afterwards.
	 */
	public function end_all( string $reason, int $user_id = 0 ): bool {
		global $wpdb;

		$table = $this->table();
		$open  = $wpdb->prepare( "FROM {$table} WHERE status IN ('active','paused') AND blog_id = %d", get_current_blog_id() ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		foreach ( (array) $wpdb->get_col( "SELECT id {$open}" ) as $id ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared above.
			$this->end( (string) $id, $reason, '', array(), '', $user_id );
		}

		// A failed read gives null, which is not "none".
		return '0' === $wpdb->get_var( "SELECT COUNT(*) {$open}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared above.
	}

	/**
	 * Ends a grant whose calls are used up, once no charged call is still
	 * running, so no call that was charged loses its result.
	 *
	 * Runs after every call. It locks no admission row, because calls that
	 * run at the same time lock their own. Plain reads are enough: at the cap
	 * no other call can be charged, so once none is running, none will be.
	 *
	 * @param string $id         Grant.
	 * @param string $request_id Request recorded on the event.
	 *
	 * @return bool Whether this call ended the grant.
	 */
	public function end_at_cap( string $id, string $request_id = '' ): bool {
		global $wpdb;

		$row = $this->get( $id );

		if ( ! $row || (int) $row['call_count'] < (int) $row['call_cap'] ) {
			return false;
		}

		$adm     = $this->storage->table( 'admissions' );
		$running = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$adm} WHERE grant_id = %s AND state = 'running' AND charged = 1", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		// A failed read gives null, which is not "none".
		return '0' === $running && $this->end( $id, 'call cap', 'call_count >= call_cap', array(), $request_id );
	}

	/**
	 * Pauses an active grant.
	 *
	 * @param string $id         Grant.
	 * @param string $reason     inactivity, customer or reclaims.
	 * @param string $condition  Extra SQL condition.
	 * @param array  $cond_args  Arguments for $condition.
	 * @param string $request_id Request recorded on the event.
	 * @param int    $user_id    WordPress user who paused it, or 0.
	 *
	 * @return bool
	 */
	public function pause( string $id, string $reason, string $condition = '', array $cond_args = array(), string $request_id = '', int $user_id = 0 ): bool {
		global $wpdb;

		$table = $this->table();
		$sql   = "UPDATE {$table} SET status = 'paused', epoch = epoch + 1 WHERE id = %s AND status = 'active'" . ( '' !== $condition ? ' AND ' . $condition : '' );

		$changed = $wpdb->query( $wpdb->prepare( $sql, array_merge( array( $id ), $cond_args ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared -- Conditional state change; prepared here.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->write_epoch_event( $id, 'pause', $reason, $request_id, $user_id );

		return true;
	}

	/**
	 * Resumes a paused grant before its expiry. The count of requests that
	 * stopped before they finished starts again, and so does the inactivity
	 * limit, unless the grant was never used.
	 *
	 * @param string $id      Grant.
	 * @param int    $user_id WordPress user who resumed it, or 0.
	 *
	 * @return bool
	 */
	public function resume( string $id, int $user_id = 0 ): bool {
		global $wpdb;

		$table = $this->table();
		$now   = time();

		$changed = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET status = 'active', epoch = epoch + 1, reclaim_count = 0, last_activity_at = IF( last_activity_at = 0, 0, %d ) WHERE id = %s AND status = 'paused' AND expires_at > %d", $now, $id, $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Conditional state change.

		if ( 1 !== $changed ) {
			return false;
		}

		$this->write_epoch_event( $id, 'resume', 'customer', '', $user_id );

		return true;
	}

	/**
	 * The newest open grant that lives with a support login.
	 *
	 * @param string $support_id Support login identifier.
	 *
	 * @return array|null
	 */
	public function open_for_support( string $support_id ): ?array {
		global $wpdb;

		if ( '' === $support_id ) {
			return null;
		}

		$table = $this->table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE support_id = %s AND status IN ('active','paused') AND expires_at > %d AND blog_id = %d ORDER BY created_at DESC LIMIT 1", $support_id, time(), get_current_blog_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Ends the other open grants of a support login when a new one replaces
	 * them. No email is sent for a replaced grant.
	 *
	 * @param string $support_id Support login identifier.
	 * @param string $keep_id    The new grant.
	 *
	 * @return int Grants ended.
	 */
	public function replace_for_support( string $support_id, string $keep_id ): int {
		global $wpdb;

		$table = $this->table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE support_id = %s AND id <> %s AND status IN ('active','paused')", $support_id, $keep_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
		$ended = 0;

		foreach ( (array) $ids as $id ) {
			if ( $this->end( (string) $id, 'replaced' ) ) {
				$this->claim_email( (string) $id );
				++$ended;
			}
		}

		return $ended;
	}

	/**
	 * Ends the open grants that live with a support login. Works on every
	 * version of the tables.
	 *
	 * @param string $support_id Support login identifier, or `all`.
	 * @param int    $user_id    WordPress user who ended support access, or 0.
	 * @param string $reason     End reason.
	 *
	 * @return void
	 */
	public function end_with_support( string $support_id, int $user_id = 0, string $reason = 'support access ended' ): void {
		global $wpdb;

		$table = $this->table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE support_id <> '' AND ( support_id = %s OR 'all' = %s ) AND status IN ('active','paused')", $support_id, $support_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.

		foreach ( (array) $ids as $id ) {
			$this->end( (string) $id, $reason, '', array(), '', $user_id );
		}
	}

	/**
	 * The support logins that open grants live with.
	 *
	 * @return string[]
	 */
	public function open_support_ids(): array {
		global $wpdb;

		$table = $this->table();

		return (array) $wpdb->get_col( "SELECT DISTINCT support_id FROM {$table} WHERE support_id <> '' AND status IN ('active','paused')" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * Writes a pause or resume event keyed by the epoch the change produced.
	 *
	 * @param string $id         Grant.
	 * @param string $kind       pause or resume.
	 * @param string $reason     Reason.
	 * @param string $request_id Request.
	 * @param int    $user_id    WordPress user, or 0.
	 *
	 * @return void
	 */
	private function write_epoch_event( string $id, string $kind, string $reason, string $request_id, int $user_id ): void {
		$row   = $this->get( $id );
		$epoch = $row ? (int) $row['epoch'] : 0;

		$this->ledger->write(
			$id,
			$kind,
			// Only the request that made the change gets here. Another change can follow at once and raise the epoch before it is read.
			$kind . ':' . $epoch . ':' . Codec::random_id(),
			array_merge(
				self::person( $user_id ),
				array(
					'request_id'    => $request_id,
					'result_status' => $reason,
				)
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
			$this->end_at_cap( $id );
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
	 * Ended grants on this site whose end email has not gone out.
	 *
	 * @param int $limit Rows.
	 *
	 * @return array[]
	 */
	public function unemailed( int $limit = 10 ): array {
		global $wpdb;

		$table = $this->table();

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, end_reason, call_count, ended_at, created_by, reference FROM {$table} WHERE status = 'ended' AND end_emailed = 0 AND blog_id = %d LIMIT %d", get_current_blog_id(), $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * Claims the end email of a grant, so only one request sends it.
	 *
	 * @param string $id Grant.
	 *
	 * @return bool Whether this call claimed it.
	 */
	public function claim_email( string $id ): bool {
		global $wpdb;

		$table = $this->table();

		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET end_emailed = 1 WHERE id = %s AND status = 'ended' AND end_emailed = 0", $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}

	/**
	 * Gives the claim of an end email back when the site could not send it, so
	 * a later pass tries again. After three days nobody waits for it.
	 *
	 * @param string $id Grant.
	 *
	 * @return void
	 */
	public function retry_email( string $id ): void {
		global $wpdb;

		$table = $this->table();

		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET end_emailed = 0 WHERE id = %s AND status = 'ended' AND ended_at > %d", $id, time() - 3 * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent table.
	}
}
