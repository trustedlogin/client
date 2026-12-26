<?php
/**
 * An agent grant made together with support access lives and ends with it.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Cron;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Every way that support access ends.
 *
 * @group agent
 */
class TrustedLoginAgentSupportTest extends AgentTestCase {

	/**
	 * Fails unless a grant ended because support access did.
	 *
	 * @param array $grant Grant row.
	 */
	private function assert_ended_with_support( array $grant ) {
		$this->assertNull( $this->support()->get_first(), 'The support login is gone.' );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
		$this->assertSame( 'support access ended', $this->grant_row( $grant['id'] )['end_reason'] );
	}

	public function test_the_test_site_reaches_no_real_service() {
		$answer = wp_remote_get( 'https://app.trustedlogin.com/' );

		$this->assertWPError( $answer );
		$this->assertSame( 'tl_test_blocked', $answer->get_error_code() );
	}

	public function test_grant_and_support_login_are_created_together() {
		global $wpdb;

		$delivery = $this->collect_deliveries();
		$grant    = $this->grant_with_agent( array( 'tl-environment', 'tl-plugins' ) );
		$hour     = HOUR_IN_SECONDS;

		$this->assertSame( 'active', $grant['status'] );
		$this->assertSame( $this->support_id(), $grant['support_id'] );
		$this->assertLessThanOrEqual( time() + 72 * $hour, (int) $grant['expires_at'], 'Agent access lasts at most 72 hours.' );
		$this->assertGreaterThan( time() + 71 * $hour, (int) $grant['expires_at'] );
		$this->assertGreaterThan( (int) $grant['expires_at'], (int) $this->support()->get_expiration( $this->support()->get_first() ), 'Support access lasts longer.' );

		$this->assertNull( $grant['request_id'] );
		$this->assertNull( $grant['run_ref'] );
		$this->assertSame( $this->key['id'], $grant['key_id'] );
		$this->assertSame( DAY_IN_SECONDS, (int) $grant['inactivity_seconds'] );
		$this->assertSame( array(), $delivery->sent, 'Nothing is sent to the vendor directly.' );

		$nullable = $wpdb->get_col( $wpdb->prepare( "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME IN ('request_id','run_ref') AND IS_NULLABLE = 'YES' ORDER BY COLUMN_NAME", $this->agent->storage()->table( 'grants' ) ) );

		$this->assertSame( array( 'request_id', 'run_ref' ), $nullable );
	}

	public function test_a_second_grant_replaces_the_first() {
		$first  = $this->grant_with_agent( array( 'tl-environment', 'tl-plugins' ) );
		$second = $this->grant_with_agent( array( 'tl-environment' ), HOUR_IN_SECONDS );

		$this->assertNotSame( $first['id'], $second['id'] );
		$this->assertSame( 'replaced', $this->grant_row( $first['id'] )['end_reason'] );
	}

	public function test_extending_support_access_leaves_the_agent_expiry_alone() {
		$grant    = $this->grant_with_agent();
		$extended = $this->client->grant_access();

		$this->assertSame( 'extend', $extended['type'] );
		$this->assertSame( $grant['expires_at'], $this->grant_row( $grant['id'] )['expires_at'] );
	}

	public function test_revoking_the_login_ends_the_grant() {
		$grant = $this->grant_with_agent();

		$this->client->revoke_access( $this->support_id() );

		$this->assert_ended_with_support( $grant );
		$this->assertContains( 'end(support access ended)', $this->event_names( $grant['id'] ) );
	}

	public function test_revoke_all_ends_the_grant() {
		$grant = $this->grant_with_agent();

		do_action( 'trustedlogin/acme-support/access/revoke', 'all' );

		$this->assertNull( $this->support()->get_first() );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_the_hourly_cleanup_of_expired_logins_ends_the_grant() {
		global $wpdb;

		$grant   = $this->grant_with_agent();
		$user_id = $this->support()->get_first()->ID;

		update_user_option( $user_id, 'tl_acme-support_expires', time() - 60 );

		// The cleanup leaves logins that were just created.
		$wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'ID' => $user_id ) );
		clean_user_cache( $user_id );

		do_action( Cron::RECONCILE_HOOK );

		$this->assert_ended_with_support( $grant );
	}

	public function test_the_scheduled_end_of_support_access_ends_the_grant() {
		$grant = $this->grant_with_agent();

		do_action( 'trustedlogin/acme-support/access/revoke', $this->support_id() );

		$this->assert_ended_with_support( $grant );
	}

	public function test_deleting_the_support_user_ends_the_grant() {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		$grant = $this->grant_with_agent();

		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $this->support()->get_first()->ID );
		} else {
			wp_delete_user( $this->support()->get_first()->ID );
		}

		$this->assert_ended_with_support( $grant );
	}

	public function test_a_request_link_grant_lives_with_active_support_access() {
		$this->collect_deliveries();
		$this->grant_with_agent();

		$grant = $this->grant_from_link();

		$this->assertIsArray( $grant );
		$this->assertSame( $this->support_id(), $grant['support_id'] );
		$this->assertEqualsWithDelta( time() + 72 * HOUR_IN_SECONDS, (int) $grant['expires_at'], 5, 'It lasts at most 72 hours.' );

		$this->client->revoke_access( 'all' );

		$this->assert_ended_with_support( $grant );
	}
}
