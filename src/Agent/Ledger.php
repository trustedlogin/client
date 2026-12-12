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
	 * @param string $kind       grant, intent, outcome, denied, checkin, pause, resume, extend, end.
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
	 * Events of a grant, newest first.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $limit    Rows.
	 *
	 * @return array[]
	 */
	public function for_grant( string $grant_id, int $limit = 50 ): array {
		global $wpdb;

		$table = $this->storage->table( 'events' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Agent log read.
			$wpdb->prepare( "SELECT * FROM {$table} WHERE grant_id = %s ORDER BY created_at DESC, kind ASC LIMIT %d", $grant_id, $limit ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix.
			ARRAY_A
		);
	}
}
