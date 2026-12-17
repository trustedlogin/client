/**
 * E2E: cron-fired support-user expiration.
 *
 * The SDK's "temporary access" promise hinges on a wp_schedule_single_event
 * registered at grant time firing at expiration time and calling
 * Cron::revoke → Revoker::revoke → SupportUser::delete. Every link
 * in that chain is unit-tested in PHPUnit; this spec validates the chain
 * end-to-end against real wp-cron.
 *
 * Why this lives in e2e (not PHPUnit):
 *
 *   - `wp cron event run <hook>` is the same code path wp-cron's
 *     scheduler hits in production (loopback request → spawn handler).
 *     PHPUnit can call the action handler directly, but that bypasses
 *     wp-cron's deduplication, locking, and process-spawn semantics.
 *   - A registration-only assertion (the action is bound to the right
 *     hook name) is in tests/test-cron.php — that doesn't need a browser
 *     stack. Only the runtime fire-and-cleanup assertion needs to land
 *     here.
 */

import { test, expect } from '@playwright/test';
import { wpCli } from './_helpers';
import { execSync } from 'child_process';
import * as path from 'path';

const E2E_DIR = path.resolve( __dirname, '..' );
const NS      = 'pro-block-builder';
const HOOK    = `trustedlogin/${ NS }/access/revoke`;

function wpCommand( args: string ): string {
	return execSync(
		`docker compose run --rm -T wp-cli-client wp ${ args }`,
		{ cwd: E2E_DIR, encoding: 'utf8', timeout: 30_000, stdio: [ 'ignore', 'pipe', 'pipe' ] },
	).toString().trim();
}

test.describe.configure( { mode: 'serial' } );

function resetState(): void {
	wpCli(
		'wp-cli-client',
		[
			'$cron = (array) get_option("cron", array());',
			'foreach ($cron as $ts => $hooks) {',
			'  if (!is_array($hooks)) { continue; }',
			'  foreach (array_keys($hooks) as $hook) {',
			'    if (0 === strpos((string) $hook, "trustedlogin/")) { unset($cron[$ts][$hook]); }',
			'  }',
			'  if (empty($cron[$ts])) { unset($cron[$ts]); }',
			'}',
			'update_option("cron", $cron);',
			// Drop any lingering TL support users so SupportUser::create()
			// doesn't bail with USER_ERR:user_exists. SupportUser::exists()
			// queries by meta_key=tl_{ns}_id, so we have to clear users
			// with that meta — not just users matching this test's email
			// (other browser-driven specs like grant-flow leave support
			// users behind too). Hits wp_users / wp_usermeta directly
			// because wp_delete_user lives in wp-admin/includes/user.php
			// and is no-op'd silently inside wp eval.
			'global $wpdb;',
			'$ids = $wpdb->get_col( $wpdb->prepare( "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = %s", "tl_' + NS + '_id" ) );',
			'foreach ( array_unique( array_map( "intval", $ids ) ) as $uid ) {',
			'  if ( $uid <= 1 ) { continue; }', // never touch admin
			'  $wpdb->delete( $wpdb->usermeta, array( "user_id" => $uid ) );',
			'  $wpdb->delete( $wpdb->users,    array( "ID"      => $uid ) );',
			'  clean_user_cache( $uid );',
			'}',
			'echo "ok";',
		].join( ' ' ),
		'reset cron-expiration state',
	);
}

test.beforeEach( () => {
	resetState();
} );

test.afterAll( () => {
	resetState();
} );

test( 'expired event fires via wp-cron → support user is deleted, schedule is cleared', async () => {
	// Mint role + user, then route through SupportUser::setup so cron
	// schedule + user-meta line up the way grant_access wires them.
	const mintOut = wpCli(
		'wp-cli-client',
		[
			'$cfg  = new \\TrustedLogin\\Config(array(',
			'  "auth"   => array("api_key" => "0123456789abcdef"),',
			`  "vendor" => array("namespace" => ${ JSON.stringify( NS ) }, "title" => "Pro Block Builder", "email" => "cron-e2e@example.test", "website" => "http://localhost:8002", "support_url" => "http://localhost:8002/support"),`,
			'));',
			'$log = new \\TrustedLogin\\Logging($cfg);',
			'(new \\TrustedLogin\\SupportRole($cfg, $log))->create();',
			'$su  = new \\TrustedLogin\\SupportUser($cfg, $log);',
			'$uid = $su->create();',
			'if (is_wp_error($uid)) { echo "USER_ERR:" . $uid->get_error_code(); exit; }',
			'$raw_identifier = \\TrustedLogin\\Encryption::get_random_hash($log);',
			'$cron = new \\TrustedLogin\\Cron($cfg, $log);',
			// Past timestamp, so the event is due when the test runs it.
			'$result = $su->setup($uid, $raw_identifier, time() - 60, $cron);',
			'if (is_wp_error($result)) { echo "SETUP_ERR:" . $result->get_error_code(); exit; }',
			'$hashed = \\TrustedLogin\\Encryption::hash($raw_identifier);',
			`$scheduled = wp_next_scheduled(${ JSON.stringify( HOOK ) }, array($hashed, "expiry"));`,
			'echo "uid=" . $uid . " | hashed=" . $hashed . " | scheduled=" . ($scheduled ? "yes" : "no");',
		].join( ' ' ),
		'mint + setup with expired schedule',
	);

	const m = mintOut.match( /uid=(\d+) \| hashed=([a-f0-9]+) \| scheduled=yes/ );
	expect( m, `mint output should match expected pattern, got: ${ mintOut }` ).not.toBeNull();
	const uid    = parseInt( m![ 1 ], 10 );
	const hashed = m![ 2 ];

	// Fire wp-cron. This is the same dispatch that wp-cron's loopback
	// hits in production: enumerate due events, invoke each handler.
	// Only this hook: --due-now also runs every other due event (update checks, auto-updates), and one of those
	// failing on a fresh install stops the run before this one.
	const ran = wpCommand( `cron event run ${ HOOK }` );

	const after = wpCli(
		'wp-cli-client',
		`echo (get_userdata(${ uid }) ? "still_exists" : "gone");`,
		'check user after cron fire',
	);
	expect( after, `cron firing on the expired event must delete the support user (cron run: ${ ran })` )
		.toBe( 'gone' );

	const stillScheduled = wpCli(
		'wp-cli-client',
		`echo (wp_next_scheduled(${ JSON.stringify( HOOK ) }, array(${ JSON.stringify( hashed ) }, "expiry")) ? "yes" : "no");`,
		'check schedule after fire',
	);
	expect( stillScheduled, 'wp_schedule_single_event must self-unschedule after firing' )
		.toBe( 'no' );
} );
