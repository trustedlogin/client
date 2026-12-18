<?php
/**
 * Integration tests for how long RevokeLock waits and how long a lock lasts.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class TrustedLoginRevokeLockTest extends WP_UnitTestCase {

	const NS = 'lock-vendor';

	/**
	 * Counts the attempts to claim a lock, and runs a callback before a chosen attempt.
	 *
	 * @param string        $id        Grant ID, or empty for the queue lock.
	 * @param int           $before    Attempt to run the callback before. Zero for never.
	 * @param callable|null $callback  Callback.
	 *
	 * @return \ArrayObject One entry per attempt.
	 */
	private function count_claim_attempts( $id, $before = 0, $callback = null ) {
		$attempts = new \ArrayObject();
		$name     = 'tl_lock_' . md5( self::NS . ':' . $id );

		add_filter(
			'query',
			function ( $query ) use ( $attempts, $name, $before, $callback ) {
				$is_claim = 0 === strpos( $query, 'INSERT IGNORE' ) && false !== strpos( $query, $name );

				if ( ! $is_claim ) {
					return $query;
				}

				$attempts[] = $query;

				if ( $before === count( $attempts ) ) {
					call_user_func( $callback );
				}

				return $query;
			}
		);

		return $attempts;
	}

	/**
	 * A grant lock is held while TrustedLogin answers, which can take seconds.
	 */
	public function test_a_busy_grant_lock_is_refused_after_one_attempt() {
		$held = RevokeLock::acquire( self::NS, 'grant' );
		$this->assertNotNull( $held );

		$attempts = $this->count_claim_attempts( 'grant' );

		$this->assertNull( RevokeLock::acquire( self::NS, 'grant' ) );
		$this->assertCount( 1, $attempts );
	}

	/**
	 * The queue lock is held only for option reads and writes.
	 */
	public function test_a_queue_write_waits_for_the_current_writer_to_finish() {
		$held = RevokeLock::acquire( self::NS );
		$this->assertNotNull( $held );

		$attempts = $this->count_claim_attempts(
			'',
			3,
			function () use ( &$held ) {
				$held = null;
			}
		);

		$this->assertNotNull( RevokeLock::acquire( self::NS ) );
		$this->assertCount( 3, $attempts );
	}

	/**
	 * A request that dies while it holds a lock cannot release it. The stored
	 * lease is what lets the next request take the lock.
	 */
	public function test_an_abandoned_lock_can_be_taken_once_its_two_minute_lease_ends() {
		global $wpdb;

		$abandoned = RevokeLock::acquire( self::NS, 'grant' );
		$this->assertNotNull( $abandoned );

		$name  = 'tl_lock_' . md5( self::NS . ':grant' );
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", $name ) );
		$this->assertMatchesRegularExpression( '/^\d+:.+$/', (string) $value, 'the lease is stored as "<expiry>:<owner>"' );

		list( $expires, $owner ) = explode( ':', $value, 2 );
		$this->assertEqualsWithDelta( time() + 2 * MINUTE_IN_SECONDS, (int) $expires, 2 );

		$set_expiry = function ( $timestamp ) use ( $wpdb, $name, $owner ) {
			$this->assertSame( 1, $wpdb->update( $wpdb->options, array( 'option_value' => $timestamp . ':' . $owner ), array( 'option_name' => $name ) ), $wpdb->last_error );
		};

		$set_expiry( time() + 30 );
		$this->assertNull( RevokeLock::acquire( self::NS, 'grant' ), 'a lease that has not ended keeps the lock' );

		$set_expiry( time() - 1 );
		$this->assertNotNull( RevokeLock::acquire( self::NS, 'grant' ), 'a lease that has ended frees the lock' );
	}
}
