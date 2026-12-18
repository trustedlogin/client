<?php
/**
 * Integration tests for the stored queue of revoke notices that still have to reach TrustedLogin.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class TrustedLoginRevokeQueueTest extends WP_UnitTestCase {

	const NS = 'queue-vendor';

	/** @var RevokeQueue */
	private $queue;

	/** @var string Name of the option that holds the queue. */
	private $key;

	public function setUp(): void {
		parent::setUp();

		$this->queue = new RevokeQueue( self::NS );
		$this->key   = 'tl_' . self::NS . '_pending_saas_revoke';
	}

	/**
	 * Stores an option the way another PHP process does: the object cache of this process is not updated.
	 *
	 * @param string $option Option name.
	 * @param array  $value  Option value.
	 */
	private function store_from_another_process( $option, array $value ) {
		global $wpdb;

		$stored = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' ) ON DUPLICATE KEY UPDATE option_value = VALUES( option_value )",
				$option,
				maybe_serialize( $value )
			)
		);

		$this->assertNotFalse( $stored, 'fixture: the option must be stored. ' . $wpdb->last_error );
	}

	/**
	 * Reads an option from the database, without the object cache.
	 *
	 * @param string $option Option name.
	 *
	 * @return mixed|null Null when there is no row.
	 */
	private function stored( $option ) {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $option ) );

		return null === $value ? null : maybe_unserialize( $value );
	}

	/**
	 * @covers \TrustedLogin\RevokeQueue::has_work
	 * @covers \TrustedLogin\RevokeQueue::enqueue
	 * @covers \TrustedLogin\RevokeQueue::finish
	 * @covers \TrustedLogin\RevokeQueue::cancel
	 */
	public function test_work_is_reported_only_while_a_notice_is_pending() {
		$added = false;

		$this->assertFalse( $this->queue->has_work() );

		$this->assertTrue( $this->queue->enqueue( 'first', 0, $added ) );
		$this->assertTrue( $this->queue->enqueue( 'second', 1, $added ) );
		$this->assertTrue( $this->queue->has_work() );

		$this->queue->finish( 'first', 0, null );
		$this->assertTrue( $this->queue->has_work(), 'one notice is still pending' );

		$this->assertTrue( $this->queue->cancel( 'second' ) );
		$this->assertSame( array(), $this->queue->read( true ) );
		$this->assertFalse( $this->queue->has_work() );
	}

	/**
	 * @covers \TrustedLogin\RevokeQueue::read
	 */
	public function test_a_refreshed_read_sees_what_another_process_stored_in_both_options() {
		$this->assertSame( array(), $this->queue->read(), 'fixture: this process has cached an empty queue' );

		$this->store_from_another_process(
			$this->key,
			array(
				'sent'    => 1,
				'waiting' => 2,
			)
		);
		$this->store_from_another_process(
			$this->key . '_fallback',
			array(
				'sent' => -1,
				'new'  => 0,
			)
		);
		$this->assertSame( array(), $this->queue->read(), 'fixture: the cached queue is out of date' );

		$expected = array(
			'waiting' => 2,
			'new'     => 0,
		);
		$this->assertSame( $expected, $this->queue->read( true ) );
	}

	/**
	 * An older Client reads only the main option, so a notice that is merely hidden can still be sent by it.
	 *
	 * @covers \TrustedLogin\RevokeQueue::cancel
	 */
	public function test_cancel_before_an_extension_deletes_a_notice_the_fallback_option_was_hiding() {
		$stored = array(
			'grant' => 1,
			'other' => 2,
		);
		update_option( $this->key, $stored, false );
		update_option( $this->key . '_fallback', array( 'grant' => -1 ), false );
		$this->assertSame( array( 'other' => 2 ), $this->queue->read( true ), 'fixture: the notice is hidden' );

		$previous = 'not set';
		$this->assertTrue( $this->queue->cancel( 'grant', false, $previous ) );

		$this->assertNull( $previous, 'a hidden notice has no attempt count to restore' );
		$this->assertSame( array( 'other' => 2 ), $this->stored( $this->key ) );
		$this->assertNull( $this->stored( $this->key . '_fallback' ) );
	}

	/**
	 * @covers \TrustedLogin\RevokeQueue::cancel
	 */
	public function test_cancel_deletes_a_notice_another_process_queued_after_this_one_read_the_queue() {
		$this->assertSame( array(), $this->queue->read(), 'fixture: this process has cached an empty queue' );
		$this->store_from_another_process( $this->key, array( 'grant' => 3 ) );
		$this->assertSame( array(), $this->queue->read(), 'fixture: the cached queue is out of date' );

		$previous = null;
		$this->assertTrue( $this->queue->cancel( 'grant', false, $previous ) );

		$this->assertSame( 3, $previous, 'the attempt count can be restored if the extension fails' );
		$this->assertNull( $this->stored( $this->key ) );
	}
}
