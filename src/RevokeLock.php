<?php
/**
 * Coordinates grant changes on the current WordPress site.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * An option's unique name admits one writer. Only its owner can release it.
 * Keep the returned object in scope for the duration of the operation.
 *
 * @internal
 * @since 1.13.0
 */
final class RevokeLock {

	/**
	 * Original site's options table, even across switch_to_blog().
	 *
	 * @var string
	 */
	private $table;

	/**
	 * Lock name.
	 *
	 * @var string
	 */
	private $name;

	/**
	 * Expiry and owner token.
	 *
	 * @var string
	 */
	private $owner;

	/**
	 * Acquire one grant or the short queue write lock. Never wait on a network
	 * request for a different grant. An interrupted request leaves a bounded lease.
	 *
	 * @param string $ns Integration namespace.
	 * @param string $id Grant ID, or empty for a queue update.
	 * @return self|null
	 */
	public static function acquire( $ns, $id = '' ) {
		global $wpdb;

		$table = $wpdb->options;
		$name  = 'tl_lock_' . md5( $ns . ':' . $id );
		$owner = ( time() + 2 * MINUTE_IN_SECONDS ) . ':' . uniqid( '', true );

		// Use the unique index directly. The options API can update a row on duplicate insert.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$insert = $wpdb->prepare( "INSERT IGNORE INTO $table (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $owner );
		// Writers only hold the queue lock for option reads and writes. Give them
		// up to a second to finish. A grant lock can span HTTP, so never wait on it.
		$tries = '' === $id ? 41 : 1;
		for ( $i = 0; $i < $tries; ++$i ) {
			$claimed = $wpdb->query( $insert ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			if ( 1 === $claimed ) {
				return new self( $table, $name, $owner );
			}
			if ( false === $claimed ) {
				return null;
			}
			if ( 0 === $i ) {
				$expired = $wpdb->query( $wpdb->prepare( "DELETE FROM $table WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, ':', 1) AS UNSIGNED) <= %d", $name, time() ) );
				if ( $expired ) {
					++$tries;
					continue;
				}
			}
			if ( $i + 1 < $tries ) {
				usleep( wp_rand( 10000, 25000 ) );
			}
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return null;
	}

	/**
	 * Keep the original owner and site for release.
	 *
	 * @param string $table Options table.
	 * @param string $name  Option name.
	 * @param string $owner Lease owner.
	 */
	private function __construct( $table, $name, $owner ) {
		$this->table = $table;
		$this->name  = $name;
		$this->owner = $owner;
	}

	/**
	 * Release on every return and exception, including on PHP versions without finally.
	 */
	public function __destruct() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete(
			$this->table,
			array(
				'option_name'  => $this->name,
				'option_value' => $this->owner,
			)
		);
	}
}
