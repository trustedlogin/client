<?php
/**
 * Append-only agent event log.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One plain INSERT per event; rows are never updated. The unique
 * (grant_id, dedupe_key) key makes each write idempotent: a duplicate means
 * the event is already written.
 */
final class Ledger {

	/**
	 * Storage.
	 *
	 * @var Storage
	 */
	private $storage;

	/**
	 * Constructor.
	 *
	 * @param Storage $storage Storage.
	 */
	public function __construct( Storage $storage ) {
		$this->storage = $storage;
	}

	/**
	 * Writes an event.
	 *
	 * @param string $grant_id   Grant.
	 * @param string $kind       grant, check, checkin, intent, outcome, denied, pause, resume, end.
	 * @param string $dedupe_key Dedupe key.
	 * @param array  $fields     Other columns.
	 *
	 * @return bool True when the event exists after the call.
	 */
	public function write( string $grant_id, string $kind, string $dedupe_key, array $fields = array() ): bool {
		global $wpdb;

		$row = array_merge(
			array(
				'id'                => Codec::random_id(),
				'grant_id'          => $grant_id,
				'kind'              => $kind,
				'dedupe_key'        => $dedupe_key,
				'request_id'        => '',
				'nonce_key'         => '',
				'admission_id'      => '',
				'operation'         => '',
				'actor_type'        => '',
				'actor_id'          => '',
				'run_id'            => '',
				'actor_approved_by' => '',
				'canonical'         => '',
				'signature'         => '',
				'key_id'            => '',
				'body'              => '',
				'result_status'     => '',
				'output_bytes'      => 0,
				'output_hash'       => '',
				'created_at'        => time(),
			),
			array_intersect_key(
				$fields,
				array_flip( array( 'request_id', 'nonce_key', 'admission_id', 'operation', 'actor_type', 'actor_id', 'run_id', 'actor_approved_by', 'canonical', 'signature', 'key_id', 'body', 'result_status', 'output_bytes', 'output_hash', 'created_at' ) )
			)
		);

		// Puts events of one second in order. A time given in seconds means its end: an `end` event written later comes last.
		$row['created_us'] = isset( $fields['created_at'] ) ? $row['created_at'] . '999999' : sprintf( '%.0f', microtime( true ) * 1000000 );

		foreach ( array(
			'actor_type'    => 10,
			'actor_id'      => 64,
			'run_id'        => 64,
			'result_status' => 64,
			'operation'     => 64,
		) as $column => $max ) {
			$row[ $column ] = substr( (string) $row[ $column ], 0, $max );
		}

		$suppress = $wpdb->suppress_errors( true );
		$inserted = $wpdb->insert( $this->storage->table( 'events' ), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Append-only agent log.
		$error    = (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppress );

		if ( 1 === $inserted ) {
			return true;
		}

		return 0 === strpos( $error, 'Duplicate entry' );
	}

	/**
	 * Whether an event is written.
	 *
	 * @param string $grant_id   Grant.
	 * @param string $dedupe_key Dedupe key.
	 *
	 * @return bool
	 */
	public function has( string $grant_id, string $dedupe_key ): bool {
		global $wpdb;

		$table = $this->storage->table( 'events' );

		return null !== $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE grant_id = %s AND dedupe_key = %s", $grant_id, $dedupe_key ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent log read.
	}

	/**
	 * SQL for the lines of a grant's call log: its events, without the start
	 * of a call that has a result. The argument is the grant.
	 *
	 * @return string
	 */
	private function lines_sql(): string {
		$table = $this->storage->table( 'events' );

		return "FROM {$table} e LEFT JOIN {$table} o ON e.kind = 'intent' AND o.grant_id = e.grant_id AND o.dedupe_key = IF( e.dedupe_key = 'intent:end', 'end', CONCAT( 'outcome:', e.admission_id ) ) WHERE e.grant_id = %s AND o.id IS NULL";
	}

	/**
	 * How many lines the call log of a grant has.
	 *
	 * @param string $grant_id Grant.
	 *
	 * @return int
	 */
	public function count_lines( string $grant_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) ' . $this->lines_sql(), $grant_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders -- Agent log read; the argument is prepared here.
	}

	/**
	 * Lines of the call log of a grant, newest first. The result of a call
	 * has the request and the actor of its start.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $limit    Lines.
	 * @param int    $offset   Lines to skip.
	 *
	 * @return array[]
	 */
	public function lines( string $grant_id, int $limit, int $offset ): array {
		global $wpdb;

		$table = $this->storage->table( 'events' );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL,WordPress.DB.PreparedSQLPlaceholders -- Agent log read; every value is prepared here.
		$lines = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT e.* ' . $this->lines_sql() . ' ORDER BY e.created_at DESC, e.created_us DESC, e.id LIMIT %d OFFSET %d',
				$grant_id,
				$limit,
				$offset
			),
			ARRAY_A
		);

		$starts = array();
		foreach ( $lines as $i => $line ) {
			if ( 'outcome' === $line['kind'] ) {
				$starts[ 'intent:' . $line['admission_id'] ] = $i;
			} elseif ( 'end' === $line['kind'] && 'vendor end' === $line['result_status'] ) {
				$starts['intent:end'] = $i;
			}
		}

		if ( ! $starts ) {
			return $lines;
		}

		$in   = implode( ',', array_fill( 0, count( $starts ), '%s' ) );
		$rows = (array) $wpdb->get_results( $wpdb->prepare( "SELECT dedupe_key, actor_type, actor_id, run_id, actor_approved_by, canonical, body FROM {$table} WHERE grant_id = %s AND dedupe_key IN ({$in})", array_merge( array( $grant_id ), array_keys( $starts ) ) ), ARRAY_A );
		// phpcs:enable

		foreach ( $rows as $row ) {
			$i           = $starts[ $row['dedupe_key'] ];
			$lines[ $i ] = array_merge( $lines[ $i ], array_diff_key( $row, array( 'dedupe_key' => 0 ) ) );
		}

		return $lines;
	}

	/**
	 * Why a grant was last paused.
	 *
	 * @param string $grant_id Grant.
	 *
	 * @return string
	 */
	public function pause_reason( string $grant_id ): string {
		global $wpdb;

		$table = $this->storage->table( 'events' );

		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT result_status FROM {$table} WHERE grant_id = %s AND kind = 'pause' ORDER BY created_at DESC, created_us DESC LIMIT 1", $grant_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Agent log read.
	}
}
