<?php
/**
 * Route checks over real HTTP against the local customer site.
 * Run: tests/agent-local/sdk-agent-run.sh
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Codec;

global $wpdb;

$agent = sdk_agent();
echo 'storage: ' . ( '' === $agent->storage()->install( true ) ? 'ready' : 'NOT READY' ) . "\n";
sdk_agent_cleanup();

$kp    = sdk_agent_keypair();
$other = sdk_agent_keypair();
sdk_agent_seed_keys( $kp );

$all_ops = array( 'tl-environment', 'tl-plugins', 'tl-php-errors', 'get-settings', 'sdk-test-write', 'sdk-test-slow', 'sdk-test-mail' );

// --- unsigned request writes nothing.
$g = sdk_agent_mint( $kp, $all_ops );
$before = sdk_agent_count( 'events', $g['id'] );
list( $code, $json ) = sdk_agent_send( array( array( 'Content-Type: application/json' ), '{}' ) );
sdk_agent_check( 'unsigned request refused as bad_request (400)', 400 === $code && 'bad_request' === $json['code'], "$code" );
sdk_agent_check( 'unsigned request wrote no event', sdk_agent_count( 'events', $g['id'] ) === $before );

// --- happy path.
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-environment' ) );
sdk_agent_check( 'tl-environment call returns 200 with a result', 200 === $code && true === $json['ok'] && isset( $json['result']['wordpress_version'] ), "$code " . wp_json_encode( $json ) );
$row = sdk_agent_grant_row( $g['id'] );
sdk_agent_check( 'call charged once', 1 === (int) $row['call_count'] && 1 === (int) $row['adm_count'], wp_json_encode( array( $row['call_count'], $row['adm_count'] ) ) );
$kinds = sdk_agent_kinds( $g['id'] );
sdk_agent_check( 'intent and released outcome recorded', in_array( 'intent', $kinds, true ) && in_array( 'outcome(released)', $kinds, true ), implode( ',', $kinds ) );
$outcome = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$agent->storage()->table('events')} WHERE grant_id=%s AND kind='outcome'", $g['id'] ), ARRAY_A );
sdk_agent_check( 'outcome stores output hash and size', 64 === strlen( $outcome['output_hash'] ) && (int) $outcome['output_bytes'] > 0 );
$intent = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$agent->storage()->table('events')} WHERE grant_id=%s AND kind='intent'", $g['id'] ), ARRAY_A );
sdk_agent_check( 'intent stores canonical string, signature and body', 0 === strpos( $intent['canonical'], "TL-AGENT-1\nPOST\nhttps://tl-customer.test\n" ) && '' !== $intent['signature'] && false !== strpos( $intent['body'], 'tl-environment' ) );
$slots_held = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$agent->storage()->table('slots')} WHERE grant_id=%s AND holder<>''", $g['id'] ) );
sdk_agent_check( 'slot freed after the call', 0 === $slots_held );

// --- /wp-json/ form: same canonical route line as ?rest_route=. Core serves
// /wp-json/ only with pretty permalinks.
if ( '' !== (string) get_option( 'permalink_structure' ) ) {
	$pretty    = sdk_agent_sign( $g, $kp, 'tl-environment' );
	$pretty[2] = 'https://tl-customer.test/wp-json/trustedlogin/v1/acme-support/agent';
	list( $code, $json ) = sdk_agent_send( $pretty );
	sdk_agent_check( 'signed call through /wp-json/trustedlogin/v1/acme-support/agent succeeds', 200 === $code && true === $json['ok'], "$code " . wp_json_encode( $json ) );
	$canon  = $wpdb->get_col( $wpdb->prepare( "SELECT canonical FROM {$agent->storage()->table('events')} WHERE grant_id=%s AND kind='intent' ORDER BY created_at", $g['id'] ) );
	$routes = array_map( function ( $c ) { return explode( "\n", $c )[3]; }, $canon );
	sdk_agent_check( 'both forms sign the same route line', 2 === count( $routes ) && array( '/trustedlogin/v1/acme-support/agent' ) === array_values( array_unique( $routes ) ), wp_json_encode( $routes ) );
	echo '      (route lines: ' . implode( ' | ', $routes ) . ")\n";
} else {
	echo "SKIP  /wp-json/ form (plain permalinks)\n";
	echo "SKIP  both forms sign the same route line (plain permalinks)\n";
	list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-environment' ) );
	sdk_agent_check( 'plain permalinks: signed call through ?rest_route= succeeds', 200 === $code && true === $json['ok'], "$code" );
}

// --- a key refresh during the run gets the test list, never the real vendor's.
$gk = sdk_agent_mint( $kp, $all_ops );
sdk_agent_seed_keys( $kp, 'active', time() - 600 );
$wpdb->update( $wpdb->options, array( 'option_value' => '0' ), array( 'option_name' => $agent->storage()->option( 'keyfetch' ) ) );
$served_before = (int) get_option( 'sdk_agent_test_key_served', 0 );
list( $code ) = sdk_agent_send( sdk_agent_sign( $gk, $kp, 'tl-environment' ) );
$cache = $agent->keys()->cached();
wp_cache_delete( 'sdk_agent_test_key_served', 'options' );
$served_after = (int) $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name='sdk_agent_test_key_served'" );
sdk_agent_check( 'key refresh during the run returns the test list', 200 === $code && $served_after === $served_before + 1 && time() - (int) $cache['generated_at'] < 30 && array( $kp['id'] ) === array_keys( $cache['keys'] ) && 'active' === sdk_agent_grant_row( $gk['id'] )['status'], wp_json_encode( array( $code, $served_before, $served_after, array_keys( (array) $cache['keys'] ) ) ) );

// --- bot actor claim with vendor approval keys.
$approver = 'Dana <script>alert(1)</script> ' . str_repeat( 'x', 120 );
$approved = array(
	'approved_by'    => $approver,
	'approved_until' => time() + 3600,
	'connector_user' => 12,
	'id'             => 'bot-1',
	'run'            => $g['run_ref'],
	'type'           => 'bot',
);
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-environment', array(), array( 'actor' => $approved ) ) );
sdk_agent_check( 'signed call with approved_by and approved_until is accepted', 200 === $code && true === $json['ok'], "$code" );
$rec = $wpdb->get_row( $wpdb->prepare( "SELECT actor_approved_by, canonical FROM {$agent->storage()->table('events')} WHERE grant_id=%s AND kind='intent' AND actor_approved_by <> '' ORDER BY created_at DESC LIMIT 1", $g['id'] ), ARRAY_A );
sdk_agent_check( 'approver recorded, cut to 100 characters, claim kept in the signed string', is_array( $rec ) && mb_substr( $approver, 0, 100 ) === $rec['actor_approved_by'] && false !== strpos( $rec['canonical'], \TrustedLogin\Agent\Codec::b64url_encode( \TrustedLogin\Agent\Codec::canonical_json( $approved ) ) ), wp_json_encode( $rec ) );
wp_set_current_user( 1 );
$log_html = $agent->screen()->access_list_html( array(), '' );
wp_set_current_user( 0 );
sdk_agent_check( 'call log shows "Bot · approved by" with the name escaped', false !== strpos( $log_html, 'Bot · approved by Dana &lt;script&gt;alert(1)&lt;/script&gt;' ) && false === strpos( $log_html, '<script>alert(1)' ) );
sdk_agent_check( 'calls without the approval keys still show the bot id', false !== strpos( $log_html, '<td>bot bot-1</td>' ) );

// --- vendor operation.
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'get-settings' ) );
sdk_agent_check( 'vendor get-settings returns blogname and timezone_string only', 200 === $code && array( 'blogname', 'timezone_string' ) === array_keys( $json['result'] ), wp_json_encode( $json ) );

// --- tl-php-errors over HTTP.
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-php-errors', array( 'since_minutes' => 1440 ) ) );
sdk_agent_check( 'tl-php-errors answers over HTTP', 200 === $code && isset( $json['result']['available'] ), "$code " . substr( wp_json_encode( $json ), 0, 300 ) );

// --- bad signature: refused, nothing written.
$snap = array( sdk_agent_count( 'events', $g['id'] ), sdk_agent_count( 'admissions', $g['id'] ), sdk_agent_grant_row( $g['id'] ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-environment', array(), array( 'sign_with' => $other ) ) );
$after = array( sdk_agent_count( 'events', $g['id'] ), sdk_agent_count( 'admissions', $g['id'] ), sdk_agent_grant_row( $g['id'] ) );
sdk_agent_check( 'bad signature refused as unauthorized (401)', 401 === $code && 'unauthorized' === $json['code'], "$code" );
sdk_agent_check( 'bad signature wrote nothing', $snap === $after );

// --- body changed after signing.
$signed    = sdk_agent_sign( $g, $kp, 'tl-environment' );
$signed[1] = '{"operation":"tl-environment","input":{"x":1}}';
list( $code ) = sdk_agent_send( $signed );
sdk_agent_check( 'body changed after signing refused (401)', 401 === $code, "$code" );

// --- stale timestamp.
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-environment', array(), array( 'ts' => time() - 120 ) ) );
sdk_agent_check( 'stale timestamp refused (401)', 401 === $code, "$code" );

// --- audience mismatch: grant made for another site.
$g2 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g2['id'], array( 'audience' => 'https://staging.example.com' ) );
$snap = sdk_agent_grant_row( $g2['id'] );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g2, $kp, 'tl-environment', array(), array( 'audience' => 'https://staging.example.com' ) ) );
sdk_agent_check( 'audience mismatch refused (401) and grant unchanged', 401 === $code && sdk_agent_grant_row( $g2['id'] ) === $snap && 0 === sdk_agent_count( 'admissions', $g2['id'] ), "$code" );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'tl-environment', array(), array( 'audience' => 'https://staging.example.com' ) ) );
sdk_agent_check( 'signature over another audience refused (401)', 401 === $code, "$code" );

// --- unknown grant.
$fake = array( 'id' => Codec::random_id(), 'run_ref' => Codec::random_id() );
list( $code ) = sdk_agent_send( sdk_agent_sign( $fake, $kp, 'tl-environment' ) );
sdk_agent_check( 'unknown grant refused (401)', 401 === $code, "$code" );

// --- replay.
$signed = sdk_agent_sign( $g, $kp, 'tl-environment' );
list( $c1 ) = sdk_agent_send( $signed );
$charged_before = (int) sdk_agent_grant_row( $g['id'] )['call_count'];
list( $c2, $j2 ) = sdk_agent_send( $signed );
sdk_agent_check( 'first send of a request succeeds', 200 === $c1, "$c1" );
sdk_agent_check( 'duplicate nonce refused as replay (409)', 409 === $c2 && 'replay' === $j2['code'], "$c2 " . wp_json_encode( $j2 ) );
sdk_agent_check( 'replay was not charged', (int) sdk_agent_grant_row( $g['id'] )['call_count'] === $charged_before );
sdk_agent_check( 'replay recorded a denied event', in_array( 'denied(replay)', sdk_agent_kinds( $g['id'] ), true ) );

// --- operation checks.
$g3 = sdk_agent_mint( $kp, array( 'tl-environment', 'tl-php-errors' ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g3, $kp, 'get-settings' ) );
sdk_agent_check( 'operation outside the grant refused as not_granted (403)', 403 === $code && 'not_granted' === $json['code'], "$code" );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g3, $kp, 'no-such-op' ) );
sdk_agent_check( 'unregistered operation refused as unknown_operation (400)', 400 === $code && 'unknown_operation' === $json['code'], "$code" );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g3, $kp, 'tl-php-errors', array( 'since_minutes' => 5000 ) ) );
sdk_agent_check( 'input outside its schema refused as invalid_input (400)', 400 === $code && 'invalid_input' === $json['code'], "$code" );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g3, $kp, 'tl-environment', array(), array( 'actor' => array( 'connector_user' => 3, 'id' => '3', 'run' => $g3['run_ref'], 'type' => 'staff' ) ) ) );
sdk_agent_check( 'staff actor on a bot grant refused as actor_not_allowed (403)', 403 === $code && 'actor_not_allowed' === $json['code'], "$code" );
sdk_agent_set( $g3['id'], array( 'operations' => wp_json_encode( array( 'tl-environment' => str_repeat( 'a', 64 ), 'tl-php-errors' => 'x' ) ) ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g3, $kp, 'tl-environment' ) );
sdk_agent_check( 'changed operation hash refused as operation_changed (400)', 400 === $code && 'operation_changed' === $json['code'], "$code" );
$aborted = sdk_agent_count( 'admissions', $g3['id'], "state='aborted' AND charged=0" );
sdk_agent_check( 'refused operation checks leave aborted, uncharged admissions', 5 === $aborted && 0 === (int) sdk_agent_grant_row( $g3['id'] )['call_count'], "$aborted" );
sdk_agent_check( 'each refusal recorded a denied event', 5 === count( array_filter( sdk_agent_kinds( $g3['id'] ), function ( $k ) { return 0 === strpos( $k, 'denied' ); } ) ), implode( ',', sdk_agent_kinds( $g3['id'] ) ) );

// --- read-only guard.
update_option( 'sdk_agent_canary', 'untouched', false );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'sdk-test-write' ) );
wp_cache_delete( 'sdk_agent_canary', 'options' );
$canary = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name='sdk_agent_canary'" );
sdk_agent_check( 'writing operation: write refused by the guard', 'untouched' === $canary, (string) $canary );
sdk_agent_check( 'writing operation: result withheld (503)', 503 === $code && 'withheld' === $json['code'], "$code " . wp_json_encode( $json ) );
sdk_agent_check( 'writing operation: outcome says guard', in_array( 'outcome(withheld:guard:sql)', sdk_agent_kinds( $g['id'] ), true ), implode( ',', sdk_agent_kinds( $g['id'] ) ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g, $kp, 'sdk-test-mail' ) );
sdk_agent_check( 'mail and HTTP refused inside an operation', 200 === $code && false === $json['result']['mail'] && true === $json['result']['http_blocked'], wp_json_encode( $json ) );
delete_option( 'sdk_agent_canary' );

// --- revoke during a slow operation.
$g4  = sdk_agent_mint( $kp, $all_ops );
$res = sdk_agent_send_many(
	array( sdk_agent_sign( $g4, $kp, 'sdk-test-slow', array( 'seconds' => 3 ) ) ),
	function () use ( $g4 ) {
		sdk_agent()->grants()->end( $g4['id'], 'customer' );
	},
	1.0
);
sdk_agent_check( 'revoke during a slow operation: result withheld, answered ended (409)', 409 === $res[0][0] && 'ended' === $res[0][1]['code'], wp_json_encode( $res ) );
$k4 = sdk_agent_kinds( $g4['id'] );
sdk_agent_check( 'revoke during a slow operation: outcome withheld and end event', in_array( 'outcome(withheld:ended)', $k4, true ) && in_array( 'end(customer)', $k4, true ), implode( ',', $k4 ) );
sdk_agent_check( 'revoke during a slow operation: admission withheld', 1 === sdk_agent_count( 'admissions', $g4['id'], "state='withheld'" ) );

// --- pause and resume during a slow operation.
$g5  = sdk_agent_mint( $kp, $all_ops );
$res = sdk_agent_send_many(
	array( sdk_agent_sign( $g5, $kp, 'sdk-test-slow', array( 'seconds' => 3 ) ) ),
	function () use ( $g5 ) {
		sdk_agent()->grants()->pause( $g5['id'], 'customer' );
		sdk_agent()->grants()->resume( $g5['id'] );
	},
	1.0
);
sdk_agent_check( 'pause and resume during a slow operation: result withheld', 503 === $res[0][0] && 'withheld' === $res[0][1]['code'] && 'active' === sdk_agent_grant_row( $g5['id'] )['status'], wp_json_encode( $res ) );

// --- two concurrent calls with one call left.
$g6 = sdk_agent_mint( $kp, $all_ops, array( 'call_cap' => 3 ) );
sdk_agent_set( $g6['id'], array( 'call_count' => 2 ) );
$res = sdk_agent_send_many(
	array(
		sdk_agent_sign( $g6, $kp, 'sdk-test-slow', array( 'seconds' => 2 ) ),
		sdk_agent_sign( $g6, $kp, 'sdk-test-slow', array( 'seconds' => 2 ) ),
	)
);
$charged = sdk_agent_count( 'admissions', $g6['id'], 'charged=1' );
$intents = sdk_agent_count( 'events', $g6['id'], "kind='intent'" );
$codes   = array( $res[0][1]['code'] ?? 'ok', $res[1][1]['code'] ?? 'ok' );
sort( $codes );
$winner  = 200 === $res[0][0] ? $res[0] : $res[1];
sdk_agent_check( 'one call left, two concurrent: exactly one charged and run', 1 === $charged && 1 === $intents && 3 === (int) sdk_agent_grant_row( $g6['id'] )['call_count'], "charged=$charged intents=$intents" );
sdk_agent_check( 'one call left, two concurrent: winner gets its result (200), loser cap_reached', array( 'cap_reached', 'ok' ) === $codes && 2 === $winner[1]['result']['slept'], wp_json_encode( $res ) );
$row6 = sdk_agent_grant_row( $g6['id'] );
sdk_agent_check( 'the call that used the last call ended the grant (call cap)', 'ended' === $row6['status'] && 'call cap' === $row6['end_reason'] );
$k6 = sdk_agent_kinds( $g6['id'] );
sdk_agent_check( 'released outcome recorded before the end event', array_search( 'outcome(released)', $k6, true ) !== false && in_array( 'end(call cap)', $k6, true ) && in_array( 'denied(cap_reached)', $k6, true ), implode( ',', $k6 ) );
echo '      (codes: ' . implode( ', ', $codes ) . ")\n";

// --- single call that uses the last call ends the grant itself.
$g6b = sdk_agent_mint( $kp, $all_ops, array( 'call_cap' => 1 ) );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g6b, $kp, 'tl-environment' ) );
sdk_agent_check( 'last call: 200, then grant ended with reason call cap', 200 === $code && 'call cap' === sdk_agent_grant_row( $g6b['id'] )['end_reason'], "$code" );

// --- last-charge worker killed: admission left running.
$g6c = sdk_agent_mint( $kp, $all_ops, array( 'call_cap' => 1 ) );
sdk_agent_set( $g6c['id'], array( 'call_count' => 1 ) );
$dead = Codec::random_id();
$wpdb->insert( $agent->storage()->table( 'admissions' ), array( 'id' => $dead, 'grant_id' => $g6c['id'], 'nonce_key' => 'test:' . $dead, 'epoch' => 1, 'operation' => 'sdk-test-slow', 'admitted_at' => time() - 60, 'deadline_at' => time() - 45, 'slot' => 1, 'charged' => 1, 'state' => 'running' ) );
$agent->grants()->reconcile();
sdk_agent_check( 'used-up grant with a running admission inside its window is not ended', 'active' === sdk_agent_grant_row( $g6c['id'] )['status'] );
$wpdb->update( $agent->storage()->table( 'admissions' ), array( 'admitted_at' => time() - 720, 'deadline_at' => time() - 705 ), array( 'id' => $dead ) );
$agent->cron();
$row6c = sdk_agent_grant_row( $g6c['id'] );
sdk_agent_check( 'killed last-charge worker: cleanup aborts it and the reconciler ends the grant (call cap)', 'ended' === $row6c['status'] && 'call cap' === $row6c['end_reason'] && 1 === sdk_agent_count( 'admissions', $g6c['id'], "state='aborted'" ), wp_json_encode( array( $row6c['status'], $row6c['end_reason'] ) ) );

// --- busy: both slots taken.
$g7  = sdk_agent_mint( $kp, $all_ops );
$res = sdk_agent_send_many(
	array(
		sdk_agent_sign( $g7, $kp, 'sdk-test-slow', array( 'seconds' => 2 ) ),
		sdk_agent_sign( $g7, $kp, 'sdk-test-slow', array( 'seconds' => 2 ) ),
		sdk_agent_sign( $g7, $kp, 'sdk-test-slow', array( 'seconds' => 2 ) ),
	)
);
$codes = array_map( function ( $r ) { return $r[1]['code'] ?? 'ok'; }, $res );
sort( $codes );
sdk_agent_check( 'three concurrent calls on two slots: two run, one busy', array( 'busy', 'ok', 'ok' ) === $codes, implode( ',', $codes ) );
sdk_agent_check( 'busy call not charged', 2 === (int) sdk_agent_grant_row( $g7['id'] )['call_count'] );

// --- pause on inactivity.
$g8 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g8['id'], array( 'last_activity_at' => time() - (int) $g8['inactivity_seconds'] - 1 ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g8, $kp, 'tl-environment' ) );
$row = sdk_agent_grant_row( $g8['id'] );
sdk_agent_check( 'call after the inactivity limit refused as paused (409)', 409 === $code && 'paused' === $json['code'], "$code" );
sdk_agent_check( 'inactivity paused the grant, epoch increased', 'paused' === $row['status'] && 2 === (int) $row['epoch'] );
$k8 = sdk_agent_kinds( $g8['id'] );
sdk_agent_check( 'pause and denied events recorded', in_array( 'pause(inactivity)', $k8, true ) && in_array( 'denied(paused)', $k8, true ), implode( ',', $k8 ) );
sdk_agent_check( 'resume works', sdk_agent()->grants()->resume( $g8['id'] ) );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g8, $kp, 'tl-environment' ) );
sdk_agent_check( 'call after resume succeeds', 200 === $code, "$code" );

// --- reservation refusals.
$g9 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g9['id'], array( 'expires_at' => time() - 1 ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g9, $kp, 'tl-environment' ) );
sdk_agent_check( 'expired grant refused as ended and ended with reason expired', 409 === $code && 'expired' === sdk_agent_grant_row( $g9['id'] )['end_reason'], "$code" );

$g10 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g10['id'], array( 'adm_slot' => (int) floor( time() / 60 ) * 1000 + 60 ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g10, $kp, 'tl-environment' ) );
sdk_agent_check( 'per-minute admission limit refused as rate_limited (429)', 429 === $code && 'rate_limited' === $json['code'], "$code" );

$g11 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g11['id'], array( 'adm_count' => 6000, 'adm_cap' => 6000 ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g11, $kp, 'tl-environment' ) );
sdk_agent_check( 'used-up admission budget ends the grant (admission_limit, 429)', 429 === $code && 'admission_limit' === $json['code'] && 'admission limit' === sdk_agent_grant_row( $g11['id'] )['end_reason'], "$code" );

// --- denial cap.
$g12 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g12['id'], array( 'denied_logged' => 500 ) );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g12, $kp, 'no-such-op' ) );
$row = sdk_agent_grant_row( $g12['id'] );
sdk_agent_check( 'past 500 denied events, refusals are counted, not logged', 1 === (int) $row['denied_count'] && 0 === sdk_agent_count( 'events', $g12['id'], "kind='denied'" ) );

// --- vendor end.
$g13 = sdk_agent_mint( $kp, $all_ops );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g13, $kp, 'end', array( 'reason' => 'ticket closed' ) ) );
$row = sdk_agent_grant_row( $g13['id'] );
sdk_agent_check( 'vendor end returns ended:true', 200 === $code && true === $json['result']['ended'], "$code " . wp_json_encode( $json ) );
sdk_agent_check( 'vendor end ends the grant', 'ended' === $row['status'] && 'vendor end' === $row['end_reason'] );
$k13 = sdk_agent_kinds( $g13['id'] );
sdk_agent_check( 'vendor end records intent and end', in_array( 'intent', $k13, true ) && in_array( 'end(vendor end)', $k13, true ), implode( ',', $k13 ) );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g13, $kp, 'tl-environment' ) );
sdk_agent_check( 'call after end refused as ended (409) with a denied event', 409 === $code && 'ended' === $json['code'] && in_array( 'denied(ended)', sdk_agent_kinds( $g13['id'] ), true ), "$code" );
list( $code, $json ) = sdk_agent_send( sdk_agent_sign( $g13, $kp, 'end', array( 'reason' => 'again' ) ) );
sdk_agent_check( 'second vendor end answers ended (409)', 409 === $code && 'ended' === $json['code'], "$code" );

// --- key status.
$g14 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_seed_keys( $kp, 'retired' );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g14, $kp, 'tl-environment' ) );
sdk_agent_check( 'retired key still accepted', 200 === $code, "$code" );
sdk_agent_seed_keys( $kp, 'revoked' );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g14, $kp, 'tl-environment' ) );
sdk_agent_check( 'revoked key refused (401) and grant ended', 401 === $code && 'vendor key revoked' === sdk_agent_grant_row( $g14['id'] )['end_reason'], "$code" );

$g15 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_seed_keys( $other );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g15, $kp, 'tl-environment' ) );
sdk_agent_check( 'key missing from the list counts as revoked', 401 === $code && 'vendor key revoked' === sdk_agent_grant_row( $g15['id'] )['end_reason'], "$code" );

$g16 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_seed_keys( $kp, 'active', time() - 700 );
$wpdb->update( $wpdb->options, array( 'option_value' => (string) time() ), array( 'option_name' => $agent->storage()->option( 'keyfetch' ) ) );
list( $code ) = sdk_agent_send( sdk_agent_sign( $g16, $kp, 'tl-environment' ) );
sdk_agent_check( 'key list older than 10 minutes with no refresh: refused (401), grant kept', 401 === $code && 'active' === sdk_agent_grant_row( $g16['id'] )['status'], "$code" );
sdk_agent_seed_keys( $kp );

// --- reconciler.
$GLOBALS['sdk_route_mail'] = array();
add_filter( 'pre_wp_mail', function ( $return, $atts ) {
	$GLOBALS['sdk_route_mail'][] = preg_match( '/Support reference: (\S+)/', (string) $atts['message'], $m ) ? $m[1] : '';
	return true;
}, 10, 2 );
$g17 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g17['id'], array( 'expires_at' => time() - 5 ) );
$g18 = sdk_agent_mint( $kp, $all_ops );
sdk_agent_set( $g18['id'], array( 'status' => 'ended', 'end_reason' => 'customer', 'ended_at' => time() ) );
$agent->cron();
sdk_agent_check( 'reconciler ends an expired grant with no traffic', 'expired' === sdk_agent_grant_row( $g17['id'] )['end_reason'] && in_array( 'end(expired)', sdk_agent_kinds( $g17['id'] ), true ) );
sdk_agent_check( 'reconciler writes the missing end event', in_array( 'end(customer)', sdk_agent_kinds( $g18['id'] ), true ) );
sdk_agent_check( 'end email sent for ended grants; end_reported stays 0 (the service has no end notice)', 1 === (int) sdk_agent_grant_row( $g17['id'] )['end_emailed'] && 1 === (int) sdk_agent_grant_row( $g18['id'] )['end_emailed'] && 0 === (int) sdk_agent_grant_row( $g17['id'] )['end_reported'] && in_array( $g17['reference'], $GLOBALS['sdk_route_mail'], true ) );

// --- no running admission or held slot left behind.
$running = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$agent->storage()->table('admissions')} WHERE state='running'" );
$held    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$agent->storage()->table('slots')} WHERE holder<>''" );
sdk_agent_check( 'no running admissions or held slots remain', 0 === $running && 0 === $held, "running=$running held=$held" );

echo 'cleaned up ' . sdk_agent_cleanup() . " test grants\n";
sdk_agent_summary();
