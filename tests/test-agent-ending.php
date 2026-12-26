<?php
/**
 * No agent call returns data once support access has ended, whatever ended it.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Cron;
use TrustedLogin\Endpoint;
use TrustedLogin\Logging;
use TrustedLogin\RevokeLock;
use TrustedLogin\RevokeQueue;
use TrustedLogin\SupportUser;
use TrustedLogin\Tests\Helpers\AgentProcess;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Each test grants support access with agent access, lets a run make a call, ends support access and calls again.
 *
 * @group agent
 */
class TrustedLoginAgentEndingTest extends AgentTestCase {

	/**
	 * Hook that revokes support access.
	 */
	const REVOKE = 'trustedlogin/acme-support/access/revoke';

	/**
	 * The agent grant made with support access.
	 *
	 * @var array
	 */
	private $grant;

	/**
	 * Identifier of the support login, as the vendor holds it.
	 *
	 * @var string
	 */
	private $identifier;

	/**
	 * User ID of the support login.
	 *
	 * @var int
	 */
	private $user_id;

	/**
	 * Secret ID of the support login at the TrustedLogin service.
	 *
	 * @var string
	 */
	private $secret_id;

	/**
	 * Grants support access with agent access, and lets a run make its first call.
	 */
	private function open_run() {
		require_once ABSPATH . 'wp-admin/includes/user.php';

		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
		}

		$this->grant      = $this->grant_with_agent();
		$user             = $this->support()->get_first();
		$this->user_id    = $user->ID;
		$this->identifier = $this->support()->get_site_hash( $user );
		$this->secret_id  = $this->support()->get_secret_id( $this->support_id() );

		$this->assertSame( 200, $this->call_from( 'first-run' )[0], 'The run gets data while support access is active.' );
	}

	/**
	 * Sends a call of a run.
	 *
	 * @param string $run Run.
	 *
	 * @return array{0: int, 1: mixed, 2: string} HTTP status, decoded body and raw body.
	 */
	private function call_from( $run ) {
		$actor = array(
			'connector_user' => 12,
			'id'             => 'bot-1',
			'run'            => $run,
			'type'           => 'bot',
		);

		return $this->call( $this->grant, 'tl-environment', array(), array( 'actor' => $actor ) );
	}

	/**
	 * Fails when a call of the open run or of a new run returns data, now or after the hourly job.
	 */
	private function assert_no_more_data() {
		foreach ( array( 'first-run', 'new-run' ) as $run ) {
			$this->assertSame( array( 409, 'ended' ), $this->code_of( $this->call_from( $run ) ), $run );
		}

		do_action( Cron::RECONCILE_HOOK );

		$this->assertSame( array( 409, 'ended' ), $this->code_of( $this->call_from( 'first-run' ) ), 'after the hourly job' );
		$this->assertSame( 'support access ended', $this->grant_row( $this->grant['id'] )['end_reason'] );
	}

	/**
	 * Status and code of an answer.
	 *
	 * @param array $answer Answer.
	 *
	 * @return array
	 */
	private function code_of( array $answer ) {
		return array( $answer[0], isset( $answer[1]['code'] ) ? $answer[1]['code'] : $answer[2] );
	}

	/**
	 * Lets support access run out.
	 */
	private function let_support_access_expire() {
		global $wpdb;

		update_user_option( $this->user_id, 'tl_acme-support_expires', time() - 60 );

		// The hourly cleanup leaves logins that were just created.
		$wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'ID' => $this->user_id ) );
		clean_user_cache( $this->user_id );
	}

	/**
	 * Follows a Revoke link on the current admin page.
	 *
	 * @param string $identifier Hash of the identifier, or "all".
	 */
	private function follow_revoke_link( $identifier ) {
		$_GET     = array(
			Endpoint::REVOKE_SUPPORT_QUERY_PARAM => AgentSite::NS,
			SupportUser::ID_QUERY_PARAM          => $identifier,
			'_wpnonce'                           => wp_create_nonce( Endpoint::REVOKE_SUPPORT_QUERY_PARAM . '|' . $identifier ),
		);
		$_REQUEST = $_GET;

		$endpoint = AgentSite::property( $this->client, 'endpoint' );
		$endpoint->maybe_revoke_support();

		$_GET     = array();
		$_REQUEST = array();
	}

	/**
	 * Runs code as if the vendor's plugin is not active.
	 *
	 * @param callable $code Code.
	 */
	private function while_plugin_is_inactive( callable $code ) {
		$hooks = array( 'delete_user', 'deleted_user', 'wpmu_delete_user', 'remove_user_from_blog' );
		$saved = array_intersect_key( $GLOBALS['wp_filter'], array_flip( $hooks ) );

		foreach ( $hooks as $hook ) {
			unset( $GLOBALS['wp_filter'][ $hook ] );
		}

		call_user_func( $code );

		foreach ( $saved as $hook => $callbacks ) {
			$GLOBALS['wp_filter'][ $hook ] = $callbacks;
		}
	}

	/**
	 * What ends support access while the vendor's plugin runs.
	 *
	 * @return array
	 */
	public function ways_to_end_support_access() {
		return array(
			'the Revoke link of a support user'          => array(
				function () {
					$this->follow_revoke_link( $this->support_id() );
				},
			),
			'the Revoke all link'                        => array(
				function () {
					$this->follow_revoke_link( 'all' );
				},
			),
			'code that revokes one by its identifier'    => array(
				function () {
					$this->client->revoke_access( $this->identifier );
				},
			),
			'code that revokes all'                      => array(
				function () {
					$this->client->revoke_access( 'all' );
				},
			),
			'code that revokes in a request without user' => array(
				function () {
					wp_set_current_user( 0 );
					do_action( self::REVOKE, 'all' );
				},
			),
			'code that deletes the support user'         => array(
				function () {
					$this->support()->delete( $this->identifier );
				},
			),
			'the timer at the end of support access'     => array(
				function () {
					$this->let_support_access_expire();
					do_action( self::REVOKE, $this->support_id(), 'expiry' );
				},
			),
			'the hourly cleanup'                         => array(
				function () {
					$this->let_support_access_expire();
					do_action( Cron::RECONCILE_HOOK );
				},
			),
			'a sign-in after support access expired'     => array(
				function () {
					$this->let_support_access_expire();
					$this->assertWPError( $this->support()->maybe_login( $this->identifier ) );
				},
			),
			'an extension that the service refuses'      => array(
				function () {
					AgentSite::$refuse_envelopes = 500;
					$this->assertWPError( $this->grant_support_access() );
				},
			),
			'Delete on the Users screen'                 => array(
				function () {
					wp_delete_user( $this->user_id );
				},
			),
		);
	}

	/**
	 * @dataProvider ways_to_end_support_access
	 */
	public function test_no_call_returns_data_after( callable $end_support_access ) {
		$this->open_run();

		// A test is a new object, and data providers run in another one.
		call_user_func( $end_support_access->bindTo( $this, $this ) );

		$this->assertNull( $this->support()->get_first(), 'The support login is gone.' );
		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assert_no_more_data();
	}

	/**
	 * @dataProvider ways_to_end_support_access
	 */
	public function test_no_call_returns_data_while_the_site_waits_for_the_service_during( callable $end_support_access ) {
		$this->open_run();

		$during = array();
		$listen = function ( $answer, $args, $url ) use ( &$during ) {
			if ( 'DELETE' === $args['method'] ) {
				$during[] = $this->grant_row( $this->grant['id'] )['status'];
				$during[] = $this->code_of( $this->call_from( 'first-run' ) );
			}

			return $answer;
		};

		add_filter( 'pre_http_request', $listen, 10, 3 );
		call_user_func( $end_support_access->bindTo( $this, $this ) );
		remove_filter( 'pre_http_request', $listen, 10 );

		if ( $during ) {
			$this->assertSame( array( 'ended', array( 409, 'ended' ) ), $during );
		}

		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );
	}

	public function test_support_access_that_ran_out_stops_the_agent_before_any_cleanup() {
		$this->open_run();
		$this->let_support_access_expire();

		$this->assertSame( 'active', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assert_no_more_data();
	}

	/**
	 * What ends support access while the vendor's plugin does not run.
	 *
	 * @return array
	 */
	public function ways_to_lose_the_support_user() {
		$ways = array( 'Delete on the Users screen' => array( 'wp_delete_user' ) );

		if ( is_multisite() ) {
			$ways['Remove on the Users screen'] = array( 'remove_user_from_blog' );
			$ways['Delete in Network Admin']    = array( 'wpmu_delete_user' );
		}

		return $ways;
	}

	/**
	 * @dataProvider ways_to_lose_the_support_user
	 */
	public function test_the_agent_stays_out_when_the_support_user_went_while_the_plugin_was_inactive( callable $remove ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$this->open_run();

		$this->while_plugin_is_inactive(
			function () use ( $remove ) {
				call_user_func( $remove, $this->user_id );
			}
		);

		$this->assertSame( 'active', $this->grant_row( $this->grant['id'] )['status'], 'Nothing ran that could end it.' );
		$this->assert_no_more_data();
	}

	public function test_the_hourly_job_ends_a_grant_whose_support_user_is_gone() {
		$this->open_run();

		$this->while_plugin_is_inactive(
			function () {
				wp_delete_user( $this->user_id );
			}
		);

		do_action( Cron::RECONCILE_HOOK );

		$row = $this->grant_row( $this->grant['id'] );

		$this->assertSame( array( 'ended', 'support access ended' ), array( $row['status'], $row['end_reason'] ) );
	}

	public function test_an_administrator_visit_does_the_hourly_job_on_a_site_without_it() {
		$this->open_run();
		$old = $this->mint();
		$this->agent->grants()->end( $old['id'], 'replaced' );
		$this->change_grant( $old['id'], array( 'ended_at' => time() - 91 * DAY_IN_SECONDS ) );
		$this->let_support_access_expire();

		$cron = new Cron( $this->agent->config(), new Logging( $this->agent->config() ) );

		wp_clear_scheduled_hook( Cron::RECONCILE_HOOK );
		$cron->maybe_reconcile_without_core_event();

		$this->assertSame( 'support access ended', $this->grant_row( $this->grant['id'] )['end_reason'] );
		$this->assertCount( 1, $this->mails, 'The customer gets the email about the end.' );
		$this->assertSame( array(), $this->grant_row( $old['id'] ), 'A log older than 90 days is deleted.' );
		$this->assertSame( 0, $this->count_rows( 'slots', $old['id'] ) + $this->count_rows( 'events', $old['id'] ) );

		$this->change_grant( $this->grant['id'], array( 'end_emailed' => 0 ) );
		$cron->maybe_reconcile_without_core_event();

		$this->assertCount( 1, $this->mails, 'Once an hour, and not at every visit.' );
	}

	/**
	 * How agent access is turned off, as a job of tests/Helpers/agent-process.php.
	 *
	 * @return array
	 */
	public function ways_to_turn_agents_off() {
		return array(
			'with the TRUSTEDLOGIN_DISABLE constant' => array( 'disabled' ),
			'by an update of the plugin'             => array( 'agents-off' ),
		);
	}

	/**
	 * Does something in a process where agent access is turned off.
	 *
	 * @param string $how   See ways_to_turn_agents_off().
	 * @param array  $given What the process does.
	 */
	private function while_agents_are_off( $how, array $given ) {
		$process = new AgentProcess( $how );
		$process->give( $given );
		$this->assertSame( 'ok', $process->answer() );
		wp_cache_flush();
	}

	/**
	 * @dataProvider ways_to_turn_agents_off
	 */
	public function test_the_agent_stays_out_when_the_support_user_went_while_agents_were_turned_off( $how ) {
		$this->open_run();
		$this->while_agents_are_off( $how, array( 'delete' => $this->user_id ) );

		$this->assertNull( $this->support()->get_first() );
		$this->assert_no_more_data();
	}

	/**
	 * @dataProvider ways_to_turn_agents_off
	 */
	public function test_support_access_that_ran_out_while_agents_were_turned_off_ends_the_grant( $how ) {
		$this->open_run();
		$this->let_support_access_expire();
		$this->while_agents_are_off( $how, array( 'hourly' => true ) );

		$this->assertNull( $this->support()->get_first() );
		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assert_no_more_data();
	}

	/**
	 * @dataProvider ways_to_turn_agents_off
	 */
	public function test_the_hourly_job_goes_on_while_agents_are_turned_off( $how ) {
		$this->open_run();
		$old = $this->mint();
		$this->agent->grants()->end( $old['id'], 'customer' );
		$this->change_grant( $old['id'], array( 'ended_at' => time() - 91 * DAY_IN_SECONDS ) );

		$this->while_agents_are_off(
			$how,
			array(
				'delete' => $this->user_id,
				'hourly' => true,
			)
		);

		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assertSame( array(), $this->grant_row( $old['id'] ), 'A log older than 90 days is deleted.' );
		$this->assertSame( 0, $this->count_rows( 'slots', $old['id'] ) + $this->count_rows( 'events', $old['id'] ) );
	}

	public function test_a_database_error_while_looking_for_the_support_login_asks_for_a_new_call() {
		global $wpdb;

		$this->open_run();

		$break = static function ( $query ) use ( $wpdb ) {
			return false !== strpos( $query, "'tl_acme-support_id'" ) && 0 === stripos( ltrim( $query ), 'SELECT' ) ? 'SELECT broken FROM nowhere_at_all' : $query;
		};

		wp_cache_flush();
		$suppress = $wpdb->suppress_errors( true );
		add_filter( 'query', $break );
		$answer = $this->call_from( 'first-run' );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		wp_cache_flush();

		$this->assertSame( array( 429, 'busy' ), $this->code_of( $answer ) );
		$this->assertSame( 'active', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assertSame( 200, $this->call_from( 'first-run' )[0] );
	}

	/**
	 * @dataProvider ways_to_end_support_access
	 */
	public function test_ending_support_access_works_while_the_tables_wait_for_an_update( callable $end_support_access ) {
		$this->open_run();

		update_option( $this->agent->storage()->option( 'agent_schema' ), '5' );
		call_user_func( $end_support_access->bindTo( $this, $this ) );

		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );

		do_action( Cron::RECONCILE_HOOK );

		$this->assertTrue( $this->agent->storage()->ready() );
		$this->assert_no_more_data();
	}

	/**
	 * @dataProvider ways_to_revoke
	 */
	public function test_a_revoke_during_an_extension_ends_agent_access( callable $revoke ) {
		$this->open_run();

		$lock = RevokeLock::acquire( AgentSite::NS, $this->secret_id );
		$this->assertInstanceOf( RevokeLock::class, $lock );

		call_user_func( $revoke->bindTo( $this, $this ) );
		unset( $lock );

		$this->assertInstanceOf( 'WP_User', $this->support()->get_first(), 'The extension holds the support login.' );
		$this->assert_no_more_data();
	}

	public function ways_to_revoke() {
		return array_slice( $this->ways_to_end_support_access(), 0, 5 );
	}

	public function test_revoking_one_support_user_leaves_access_from_a_link() {
		$this->open_run();
		$from_a_link = $this->mint();

		$this->follow_revoke_link( $this->support_id() );

		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assertSame( 'active', $this->grant_row( $from_a_link['id'] )['status'] );

		$this->follow_revoke_link( 'all' );

		$this->assertSame( 'ended', $this->grant_row( $from_a_link['id'] )['status'] );
	}

	public function test_an_expiry_timer_leaves_access_that_was_extended() {
		$this->open_run();

		do_action( self::REVOKE, $this->support_id(), 'expiry' );

		$this->assertInstanceOf( 'WP_User', $this->support()->get_first() );
		$this->assertSame( 200, $this->call_from( 'first-run' )[0] );
	}

	public function test_revoke_ends_agent_access_before_another_copy_of_the_sdk_revokes() {
		$this->open_run();

		$status = '';

		// A sibling plugin with an older SDK, loaded first, tells the service and removes the user from this hook.
		remove_all_actions( self::REVOKE, 1 );
		add_action(
			self::REVOKE,
			function () use ( &$status ) {
				$status = $this->grant_row( $this->grant['id'] )['status'];
			},
			1
		);
		do_action( self::REVOKE, $this->support_id() );

		$this->assertSame( 'ended', $status );
	}

	public function test_removing_the_support_user_from_one_site_ends_its_grant() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only a network has Remove.' );
		}

		$this->open_run();
		remove_user_from_blog( $this->user_id, get_current_blog_id() );

		$this->assertSame( 'ended', $this->grant_row( $this->grant['id'] )['status'] );
		$this->assert_no_more_data();
	}

	public function test_network_admin_delete_ends_the_grant_on_the_site_that_has_it() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only a network has a Network Admin.' );
		}

		$blog_id = $this->new_site();
		switch_to_blog( $blog_id );
		$this->publish_keys( $this->key );
		$this->open_run();
		restore_current_blog();

		// Network Admin runs on the main site.
		wpmu_delete_user( $this->user_id );

		switch_to_blog( $blog_id );
		$row = $this->grant_row( $this->grant['id'] );
		$this->assertSame( array( 'ended', 'support access ended' ), array( $row['status'], $row['end_reason'] ) );
		$this->assert_no_more_data();
		$this->assertArrayHasKey( $this->secret_id, ( new RevokeQueue( AgentSite::NS ) )->read( true ), 'The site that had the grant tells the service.' );
		restore_current_blog();
	}

	public function test_a_deleted_support_user_is_reported_to_the_service() {
		$this->open_run();
		$this->assertArrayHasKey( $this->secret_id, AgentSite::read_list( AgentSite::ENVELOPES ) );

		wp_delete_user( $this->user_id );

		$this->assertSame( array( $this->secret_id => 0 ), ( new RevokeQueue( AgentSite::NS ) )->read( true ), 'One notice waits.' );
		$this->assertNotFalse( wp_next_scheduled( 'trustedlogin/acme-support/site/retry_revoke', array( 'initial' ) ) );

		do_action( 'trustedlogin/acme-support/site/retry_revoke', 'initial' );

		$this->assertArrayNotHasKey( $this->secret_id, AgentSite::read_list( AgentSite::ENVELOPES ) );
		$this->assertSame( array(), ( new RevokeQueue( AgentSite::NS ) )->read( true ) );
	}

	public function test_a_grant_that_the_service_stored_without_an_answer_is_taken_back() {
		$lose_answer = static function ( $answer, $args, $url ) {
			return '/sites' === substr( $url, -6 ) ? new WP_Error( 'http_request_failed', 'Operation timed out.' ) : $answer;
		};

		add_filter( 'pre_http_request', $lose_answer, PHP_INT_MAX, 3 );
		$this->assertWPError( $this->grant_support_access( array( 'tl-environment' ) ) );
		remove_filter( 'pre_http_request', $lose_answer, PHP_INT_MAX );

		$this->assertCount( 1, AgentSite::read_list( AgentSite::ENVELOPES ), 'The service has the envelope.' );
		do_action( 'trustedlogin/acme-support/site/retry_revoke', 'initial' );

		$this->assertSame( array(), AgentSite::read_list( AgentSite::ENVELOPES ) );
	}

	public function test_removing_the_support_user_from_another_site_changes_nothing() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only a network has another site.' );
		}

		$this->open_run();
		$other = $this->new_site();
		add_user_to_blog( $other, $this->user_id, 'subscriber' );
		remove_user_from_blog( $this->user_id, $other );

		$this->assertSame( 200, $this->call_from( 'first-run' )[0] );

		switch_to_blog( $other );
		$this->assertSame( array(), ( new RevokeQueue( AgentSite::NS ) )->read( true ) );
		restore_current_blog();
	}

	/**
	 * @dataProvider ways_to_revoke
	 */
	public function test_a_revoke_is_reported_to_the_service_once( callable $revoke ) {
		$this->open_run();

		AgentSite::$requests = array();
		call_user_func( $revoke->bindTo( $this, $this ) );

		$deletes = array_filter(
			AgentSite::$requests,
			static function ( $request ) {
				return 'DELETE' === $request['args']['method'];
			}
		);

		$this->assertCount( 1, $deletes );
		$this->assertSame( array(), ( new RevokeQueue( AgentSite::NS ) )->read( true ) );
	}

	/**
	 * Refuses the next Grant or extension at the service.
	 *
	 * @return array The newest agent grant, after the hourly job.
	 */
	private function fail_to_grant() {
		AgentSite::$refuse_envelopes = 500;
		$this->assertWPError( $this->grant_support_access( array( 'tl-environment' ) ) );
		$this->assertNull( $this->support()->get_first(), 'The support login is taken back.' );

		do_action( Cron::RECONCILE_HOOK );

		return $this->agent->grants()->all()[0];
	}

	/**
	 * The admin hears of the end also when the site could not send email at that moment.
	 */
	public function test_an_email_that_was_not_sent_is_tried_again_for_three_days() {
		global $wpdb;

		$this->grant = $this->grant_with_agent();
		$grants = $this->agent->storage()->table( 'grants' );
		$this->agent->grants()->end( $this->grant['id'], 'customer' );

		$fail = static function () {
			return false;
		};
		add_filter( 'pre_wp_mail', $fail, PHP_INT_MAX );
		$this->assertSame( 0, $this->agent->send_end_emails() );
		remove_filter( 'pre_wp_mail', $fail, PHP_INT_MAX );

		$this->assertSame( 1, $this->agent->send_end_emails() );
		$this->assertSame( 0, $this->agent->send_end_emails() );

		$wpdb->query( $wpdb->prepare( "UPDATE {$grants} SET end_emailed = 0, ended_at = %d WHERE id = %s", time() - 4 * DAY_IN_SECONDS, $this->grant['id'] ) );
		add_filter( 'pre_wp_mail', $fail, PHP_INT_MAX );
		$this->assertSame( 0, $this->agent->send_end_emails() );
		remove_filter( 'pre_wp_mail', $fail, PHP_INT_MAX );
		$this->assertSame( 0, $this->agent->send_end_emails(), 'It is not tried for ever.' );
	}

	/**
	 * Two administrators can press the buttons at the same moment.
	 */
	public function test_each_pause_has_its_line_in_the_log() {
		$this->grant = $this->grant_with_agent();
		$grants     = $this->agent->grants();
		$raised     = false;
		$is_reading = false;
		$filter     = function ( $query ) use ( &$filter, &$raised, &$is_reading, $grants ) {
			// The first pause reads the grant again to write its line. The other administrator resumes and pauses before that.
			if ( ! $raised && ! $is_reading && 0 === strpos( $query, 'SELECT' ) ) {
				$is_reading = true;
				$is_paused  = 'paused' === $grants->get( $this->grant['id'] )['status'];
				$is_reading = false;
				if ( ! $is_paused ) {
					return $query;
				}
				$raised = true;
				remove_filter( 'query', $filter );
				$grants->resume( $this->grant['id'], 1 );
				$grants->pause( $this->grant['id'], 'second' );
			}
			return $query;
		};
		add_filter( 'query', $filter );
		$grants->pause( $this->grant['id'], 'first' );
		remove_filter( 'query', $filter );

		$this->assertTrue( $raised );
		$reasons = array_column( $this->events( $this->grant['id'], 'pause' ), 'result_status' );
		sort( $reasons );
		$this->assertSame( array( 'first', 'second' ), $reasons );
	}

	public function test_a_grant_that_fails_sends_no_email() {
		$grant = $this->fail_to_grant();

		$this->assertSame( array( 'ended', 'delivery failed' ), array( $grant['status'], $grant['end_reason'] ) );
		$this->assertSame( array(), $this->mails );

		$this->grant = $grant;
		$this->assertSame( array( 409, 'ended' ), $this->code_of( $this->call_from( 'first-run' ) ) );
	}

	public function test_agent_access_added_with_an_extension_that_fails_sends_no_email() {
		$this->assertIsArray( $this->grant_support_access() );

		$this->assertSame( 'delivery failed', $this->fail_to_grant()['end_reason'] );
		$this->assertSame( array(), $this->mails );
	}

	public function test_agent_access_that_a_failed_extension_ends_sends_one_email() {
		$this->open_run();
		$this->change_grant( $this->grant['id'], array( 'created_at' => time() - HOUR_IN_SECONDS ) );

		$this->assertSame( 'delivery failed', $this->fail_to_grant()['end_reason'] );
		$this->assertSame( 'support access ended', $this->grant_row( $this->grant['id'] )['end_reason'] );
		$this->assertCount( 1, $this->mails, 'The customer hears about the end of access the vendor had.' );
	}
}
