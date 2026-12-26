<?php
/**
 * The call log on the Grant Support Access page.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\CallLog;
use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Route;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * The customer reads who did what, and can reach every request.
 *
 * @group agent
 */
class TrustedLoginAgentLogTest extends AgentTestCase {

	/**
	 * The rows of a grant's call log on the page, as text.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $page     Page of the log.
	 *
	 * @return array[] The text of each cell, by row.
	 */
	private function rows_of( $grant_id, $page = 1 ) {
		$_GET = array(
			'tl_agent_log'      => $grant_id,
			'tl_agent_log_page' => (string) $page,
		);

		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?>' . $this->agent->screen()->top_html( array(), '' ), LIBXML_NOERROR );
		$_GET = array();

		$path = new DOMXPath( $document );
		$rows = array();

		foreach ( $path->query( "//*[@id='tl-agent-log-{$grant_id}']//tbody/tr" ) as $row ) {
			$cells = array();

			foreach ( $path->query( 'td', $row ) as $cell ) {
				$cells[] = trim( preg_replace( '/\s+/', ' ', $cell->textContent ) );
			}

			$rows[] = $cells;
		}

		return $rows;
	}

	/**
	 * Adds the events of calls that were answered.
	 *
	 * @param string $grant_id Grant.
	 * @param int    $count    Calls.
	 * @param int    $from     Time of the first. The next ones are a second apart.
	 */
	private function add_calls( $grant_id, $count, $from ) {
		for ( $i = 0; $i < $count; $i++ ) {
			$fields = array(
				'admission_id' => Codec::random_id(),
				'operation'    => 'tl-environment',
				'actor_type'   => 'bot',
				'actor_id'     => 'bot-1',
				'body'         => (string) wp_json_encode( array( 'input' => array( 'number' => $i ), 'operation' => 'tl-environment' ) ),
				'created_at'   => $from + $i,
			);

			$this->agent->ledger()->write( $grant_id, 'intent', 'intent:' . $fields['admission_id'], $fields );
			$this->agent->ledger()->write( $grant_id, 'outcome', 'outcome:' . $fields['admission_id'], array_merge( $fields, array( 'body' => '', 'result_status' => 'released', 'output_bytes' => 2048 ) ) );
		}
	}

	public function test_every_call_can_be_reached_and_has_one_row() {
		$grant = $this->mint();
		$this->add_calls( $grant['id'], 60, time() - HOUR_IN_SECONDS );

		$seen  = array();
		$sizes = array();

		for ( $page = 1; $page <= 4; $page++ ) {
			$rows    = $this->rows_of( $grant['id'], $page );
			$sizes[] = count( $rows );

			foreach ( $rows as $row ) {
				if ( preg_match( '/number: (\d+)/', implode( ' ', $row ), $match ) ) {
					$seen[] = (int) $match[1];
				}
			}
		}

		$this->assertSame( array( 25, 25, 11, 11 ), $sizes, '60 calls and the grant. A page past the last is the last.' );
		$this->assertSame( range( 59, 0 ), array_slice( $seen, 0, 60 ), 'Newest first, none missing.' );

		$html = $this->agent->screen()->top_html( array(), '' );

		$this->assertStringContainsString( '1 to 25 of 61', $html );
		$this->assertStringContainsString( 'tl_agent_log=' . $grant['id'] . '&#038;tl_agent_log_page=2#tl-agent-log-' . $grant['id'], $html );
	}

	public function test_every_agent_access_can_be_reached() {
		global $wpdb;

		$ids = array();

		for ( $i = 0; $i < 45; $i++ ) {
			$ids[] = $this->mint()['id'];
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$this->agent->storage()->table( 'grants' )} SET status = 'ended', ended_at = %d, end_emailed = 1", time() ) );

		$seen = array();

		for ( $page = 1; $page <= 3; $page++ ) {
			$_GET['tl_agent_list_page'] = (string) $page;
			preg_match_all( '/data-grant="([0-9a-f]+)"/', $this->agent->screen()->top_html( array(), '' ), $match );
			$seen = array_merge( $seen, $match[1] );
		}

		sort( $ids );
		sort( $seen );
		$this->assertSame( $ids, $seen );
	}

	public function test_the_older_calls_of_an_access_on_a_later_page_can_be_opened() {
		global $wpdb;

		for ( $i = 0; $i < 45; $i++ ) {
			$this->mint();
		}

		$wpdb->query( $wpdb->prepare( "UPDATE {$this->agent->storage()->table( 'grants' )} SET status = 'ended', ended_at = %d, end_emailed = 1", time() ) );
		$_GET['tl_agent_list_page'] = '2';

		preg_match( '/data-grant="([0-9a-f]+)"/', $this->agent->screen()->top_html( array(), '' ), $match );

		for ( $i = 0; $i < 30; $i++ ) {
			$this->agent->ledger()->write( $match[1], 'denied', 'denied:' . $i );
		}

		preg_match( '/href="([^"]*tl_agent_log_page=2[^"]*)"/', $this->agent->screen()->top_html( array(), '' ), $link );
		parse_str( (string) wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $_GET );

		$html = $this->agent->screen()->top_html( array(), '' );

		$this->assertStringContainsString( 'data-grant="' . $match[1] . '"', $html );
		$this->assertStringContainsString( '<details id="tl-agent-log-' . $match[1] . '" open>', $html );
	}

	public function test_end_all_is_offered_when_the_open_access_is_on_another_page() {
		for ( $i = 0; $i < 21; $i++ ) {
			$this->mint();
		}

		$_GET['tl_agent_list_page'] = '2';

		$this->assertStringContainsString( 'name="tl_agent_end_all"', $this->agent->screen()->top_html( array(), '' ) );
	}

	public function test_a_call_is_shown_in_words() {
		$grant = array_merge( $this->grant_with_agent( array( 'sdk-test-slow' ) ), array( 'run_ref' => 'run-1' ) );
		$actor = array(
			'approved_by' => 'Jane',
			'id'          => 'bot-1',
			'name'        => 'Acme Helper',
			'run'         => 'run-1',
			'type'        => 'bot',
		);

		$this->assertSame( 200, $this->call( $grant, 'sdk-test-slow', array( 'seconds' => 0 ), array( 'actor' => $actor ) )[0] );
		$this->assertSame( 403, $this->call( $grant, 'tl-environment', array(), array( 'actor' => $actor ) )[0] );

		$rows = array_map(
			static function ( $row ) {
				return array_slice( $row, 1 );
			},
			$this->rows_of( $grant['id'] )
		);
		$who  = 'Acme Helper (bot), approved by Jane';

		$this->assertContains( array( $who, 'Test: sleeps Asked for: seconds: 0', 'Sent to Acme (11 B)' ), $rows );
		$this->assertContains( array( $who, 'Read WordPress and server versions', 'Refused: you did not allow this action' ), $rows );
		$this->assertContains( array( $who, 'The agent started a run', 'Counted as one support login' ), $rows );
		$this->assertContains( array( wp_get_current_user()->display_name, 'AI agent access allowed Test: sleeps', '' ), $rows );
		$this->assertCount( 4, $rows );
	}

	public function test_the_log_names_what_an_allowed_action_reads_and_a_check() {
		$this->agent->registry()->describe( 'style', array( 'label' => 'Look at the style', 'options' => array( 'other_plugin_settings' => 'Button color' ) ) );
		$grant  = array_merge( $this->grant_with_agent( array( 'style' ) ), array( 'run_ref' => 'run-1' ) );
		$record = json_decode( $this->events( $grant['id'], 'grant' )[0]['body'], true );

		$this->assertSame( array( 'fields' => array( 'other_plugin_settings' => 'Button color' ) ), $record['operations']['style']['reads'] );

		$this->assert_answered( $this->call( $grant, 'check' ) );

		$rows = array_column( $this->rows_of( $grant['id'] ), 3, 2 );

		$this->assertArrayHasKey( 'AI agent access allowed Look at the style (other_plugin_settings)', $rows );
		$this->assertSame( 'Nothing was read', $rows['Acme checked that this access works'] );
	}

	public function test_a_member_of_the_support_team_is_named() {
		$grant = $this->mint( array( 'tl-environment' ), array( 'actor_policy' => 'staff' ) );
		$actor = array(
			'id'   => '7',
			'run'  => $grant['run_ref'],
			'type' => 'staff',
		);

		$this->call( $grant, 'tl-environment', array(), array( 'actor' => $actor ) );
		$this->assertSame( 'Support team member 7', $this->rows_of( $grant['id'] )[0][1] );

		$this->call( $grant, 'tl-environment', array(), array( 'actor' => array_merge( $actor, array( 'name' => 'Sam <b>', 'run' => 'run-2' ) ) ) );
		$this->assertContains( 'Sam <b> (support team)', array_column( $this->rows_of( $grant['id'] ), 1 ) );
	}

	public function test_what_people_did_is_shown_in_words() {
		$grant = $this->grant_with_agent();
		$admin = wp_get_current_user()->display_name;
		$this->post_agent_form( 'pause', $grant['id'] );
		$this->post_agent_form( 'resume', $grant['id'] );

		$support = $this->support()->get_first();
		$support->set_role( 'administrator' );
		wp_set_current_user( $support->ID );
		$this->post_agent_form( 'end', $grant['id'] );
		wp_set_current_user( 1 );

		$rows = array();

		foreach ( $this->rows_of( $grant['id'] ) as $row ) {
			$rows[ $row[2] ] = array( $row[1], $row[3] );
		}

		$this->assertSame( array( $admin, 'Paused on this page' ), $rows['AI agent access paused'] );
		$this->assertSame( array( $admin, '' ), $rows['AI agent access resumed'] );
		$this->assertSame( array( $support->display_name . ' (support login)', 'A support login on this site ended it' ), $rows['AI agent access ended'] );

		$html = $this->agent->screen()->top_html( array(), '' );

		$this->assertStringContainsString( 'Ended: a support login on this site ended it', $html );
		$this->assertStringContainsString( 'Read WordPress and server versions</div>', $html, 'The list names actions as the form does.' );
	}

	public function test_a_support_end_names_the_support_team() {
		$grant = $this->mint();

		$this->call( $grant, 'end' );

		$row = $this->rows_of( $grant['id'] )[0];

		$this->assertSame( array( 'Support bot bot-1', 'AI agent access ended', 'The support team ended it' ), array_slice( $row, 1 ) );
		$this->assertCount( 2, $this->rows_of( $grant['id'] ) );
	}

	public function test_the_list_says_why_access_is_paused() {
		$grant = $this->mint();
		$this->change_grant( $grant['id'], array( 'last_activity_at' => time() - 2 * HOUR_IN_SECONDS ) );
		$this->call( $grant );

		$this->assertStringContainsString( 'Paused: no agent activity', $this->agent->screen()->top_html( array(), '' ) );
	}

	public function test_what_happened_in_one_second_is_in_its_order() {
		global $wpdb;

		$grant  = $this->mint();
		$grants = $this->agent->grants();

		$grants->pause( $grant['id'], 'customer', '', array(), '', 1 );
		$this->assert_refused( 409, 'paused', $this->call( $grant ) );
		$grants->resume( $grant['id'], 1 );
		$this->assert_answered( $this->call( $grant ) );

		for ( $i = 0; $i < 3; $i++ ) {
			$grants->pause( $grant['id'], 'customer', '', array(), '', 1 );
			$grants->resume( $grant['id'], 1 );
		}

		// The tenth change of the grant.
		$grants->pause( $grant['id'], 'inactivity' );

		$wpdb->update( $this->agent->storage()->table( 'events' ), array( 'created_at' => time() ), array( 'grant_id' => $grant['id'] ) );

		$short = array(
			'AI agent access allowed' => 'allowed',
			'AI agent access paused'  => 'paused',
			'AI agent access resumed' => 'resumed',
			'Read WordPress and server versions' => 'call',
		);
		$order = array();

		foreach ( $this->rows_of( $grant['id'] ) as $row ) {
			$order[] = 'call' === $short[ $row[2] ] ? substr( $row[3], 0, 7 ) : $short[ $row[2] ];
		}

		$this->assertSame( array( 'allowed', 'paused', 'Refused', 'resumed', 'Sent to', 'paused', 'resumed', 'paused', 'resumed', 'paused', 'resumed', 'paused' ), array_reverse( $order ) );
		$this->assertStringContainsString( 'Paused: no agent activity', $this->agent->screen()->top_html( array(), '' ), 'The last reason counts.' );
	}

	public function test_an_end_that_is_written_later_comes_last() {
		$grant = $this->mint();

		$this->call( $grant );
		$this->change_grant(
			$grant['id'],
			array(
				'status'     => 'ended',
				'end_reason' => 'customer',
				'ended_at'   => $this->events( $grant['id'], 'outcome' )[0]['created_at'],
			)
		);
		$this->agent->cron();

		$this->assertSame( 'AI agent access ended', $this->rows_of( $grant['id'] )[0][2] );
	}

	/**
	 * @dataProvider time_formats
	 */
	public function test_seconds_are_in_the_right_place( $format, $shown ) {
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', $format );

		$grant = $this->mint();
		$this->agent->ledger()->write( $grant['id'], 'pause', 'pause:9', array( 'created_at' => strtotime( '2035-08-12 14:51:52 UTC' ) ) );

		$this->assertSame( '2035-08-12 ' . $shown, $this->rows_of( $grant['id'] )[0][0] );
	}

	public function time_formats() {
		return array(
			'12 hours'       => array( 'g:i a', '2:51:52 pm' ),
			'24 hours'       => array( 'H:i', '14:51:52' ),
			'with a letter'  => array( 'G\hi', '14h51:52' ),
			'with seconds'   => array( 'H:i:s', '14:51:52' ),
		);
	}

	public function test_every_code_has_words() {
		$reasons = array( 'key_status', 'withheld', 'deadline', 'stopped', 'exception', 'no_output', 'invalid_output', 'withheld_secret', 'output_too_large', 'guard:sql', 'guard:switch_blog', 'guard:output', 'guard:removed', 'permission:denied' );
		$codes   = array_merge( array_keys( Route::HTTP_STATUS ), $reasons );

		foreach ( array_diff( $codes, array( 'bad_request', 'unauthorized' ) ) as $code ) {
			$this->assertMatchesRegularExpression( '/^[^_:]+ [^_:]+$/', CallLog::reason_text( $code ), $code );
		}

		$this->assertSame( 'the action reported an error (no_orders)', CallLog::reason_text( 'vendor:no_orders' ) );
	}

	public function test_what_the_vendor_sends_is_shown_as_text() {
		$grant = $this->mint();
		$this->call( $grant, 'tl-environment', array( '<script>alert(1)</script>' => '<img src=x>', 'long' => str_repeat( 'a', 5000 ) ) );

		$html = $this->agent->screen()->top_html( array(), '' );

		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( str_repeat( 'a', 400 ), $html );
	}
}
