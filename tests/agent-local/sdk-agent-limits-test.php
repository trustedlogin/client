<?php
/**
 * The charge is one statement with no MySQL session variable, the call that
 * uses the last call ends the grant at once, the admin who granted access
 * gets one email when it ends, and an operation result holding this site's
 * database password or salts is withheld. In-process.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Registry;

global $wpdb;

$agent = sdk_agent();
$agent->storage()->install( true );
sdk_agent_cleanup();

$kp = sdk_agent_keypair();
sdk_agent_seed_keys( $kp );

/** Runs one signed call through the route handler in this process. */
function sdk_limits_call( array $signed ) {
	$request = new WP_REST_Request( 'POST', '/trustedlogin/v1/acme-support/agent' );
	foreach ( $signed[0] as $header ) {
		list( $name, $value ) = explode( ': ', $header, 2 );
		$request->set_header( $name, $value );
	}
	$request->set_body( $signed[1] );
	$user = get_current_user_id();
	wp_set_current_user( 0 );
	$response = sdk_agent()->route()->handle( $request );
	wp_set_current_user( $user );
	return $response;
}

// --- One-statement charge.
// A connection that loses session state between statements (a proxy or a
// pooled connection) reads back NULL for any session variable.
$GLOBALS['sdk_limits_queries'] = array();
$lose_session = function ( $query ) {
	$GLOBALS['sdk_limits_queries'][] = $query;
	return preg_replace( '/SELECT\s+@tl_agent_call_count/i', 'SELECT NULL', $query );
};

$g1 = sdk_agent_mint( $kp, array( 'get-settings' ), array( 'call_cap' => 1 ) );
add_filter( 'query', $lose_session );
$res = sdk_limits_call( sdk_agent_sign( $g1, $kp, 'get-settings' ) );
remove_filter( 'query', $lose_session );
$data = $res->get_data();
sdk_agent_check( 'the call with the last call of the grant returns its result', 200 === $res->get_status() && ! empty( $data['ok'] ), wp_json_encode( $data ) );
$after = sdk_agent_grant_row( $g1['id'] );
sdk_agent_check( 'the call that used the last call ends the grant at once (call cap)', 'ended' === $after['status'] && 'call cap' === $after['end_reason'] && 1 === (int) $after['call_count'], wp_json_encode( array( $after['status'], $after['end_reason'], $after['call_count'] ) ) );

$session_vars = preg_grep( '/@tl_agent/i', $GLOBALS['sdk_limits_queries'] );
sdk_agent_check( 'no statement in the call uses a MySQL session variable', array() === $session_vars, implode( ' | ', array_map( function ( $q ) { return substr( $q, 0, 80 ); }, $session_vars ) ) );
$adm         = $agent->storage()->table( 'admissions' );
$slot_writes = preg_grep( '/^UPDATE\s+' . preg_quote( $adm, '/' ) . '\s+SET\s+slot\s*=/i', $GLOBALS['sdk_limits_queries'] );
sdk_agent_check( 'the charge records the slot in the same statement', array() === $slot_writes );
$charge = preg_grep( '/SET g\.call_count = g\.call_count \+ 1.*a\.charged = 1.*a\.slot = /s', $GLOBALS['sdk_limits_queries'] );
sdk_agent_check( 'one charge statement counts the call, marks the admission charged and records its slot', 1 === count( $charge ) );
$row = $wpdb->get_row( $wpdb->prepare( "SELECT charged, slot, state FROM {$adm} WHERE grant_id = %s", $g1['id'] ), ARRAY_A );
sdk_agent_check( 'the admission is charged, released and holds its slot number', is_array( $row ) && 1 === (int) $row['charged'] && in_array( (int) $row['slot'], array( 1, 2 ), true ) && 'released' === $row['state'], wp_json_encode( $row ) );

// The next call is refused.
$res2 = sdk_limits_call( sdk_agent_sign( $g1, $kp, 'get-settings' ) );
sdk_agent_check( 'the next call is refused', 200 !== $res2->get_status() || empty( $res2->get_data()['ok'] ), wp_json_encode( $res2->get_data() ) );

// A grant with calls left stays active.
$g2   = sdk_agent_mint( $kp, array( 'get-settings' ), array( 'call_cap' => 3 ) );
$res3 = sdk_limits_call( sdk_agent_sign( $g2, $kp, 'get-settings' ) );
sdk_agent_check( 'a grant with calls left stays active', ! empty( $res3->get_data()['ok'] ) && 'active' === sdk_agent_grant_row( $g2['id'] )['status'] && 1 === (int) sdk_agent_grant_row( $g2['id'] )['call_count'] );

// The self-test runs the same charge statement.
sdk_agent_check( 'the database self-test passes with the one-statement charge', '' === $agent->storage()->install( true ) );

// --- Email to the admin when agent access ends.
$table = $agent->storage()->table( 'grants' );
$wpdb->query( "UPDATE {$table} SET end_emailed = 1 WHERE status = 'ended'" ); // Earlier test grants.
$GLOBALS['sdk_limits_mail'] = array();
add_filter( 'pre_wp_mail', function ( $return, $atts ) {
	$GLOBALS['sdk_limits_mail'][] = $atts;
	return true;
}, 10, 2 );

$g3 = sdk_agent_mint( $kp, array( 'get-settings' ), array( 'reference' => 'SDK-AGENT-MAIL', 'created_by' => 1 ) );
$agent->grants()->end( $g3['id'], 'customer' );
$agent->cron();
$mails = array_values(
	array_filter(
		$GLOBALS['sdk_limits_mail'],
		function ( $m ) {
			return false !== strpos( (string) $m['message'], 'SDK-AGENT-MAIL' );
		}
	)
);
$admin = get_userdata( 1 );
sdk_agent_check( 'the admin who granted agent access gets one email when it ends', 1 === count( $mails ) && $admin->user_email === ( is_array( $mails[0]['to'] ) ? $mails[0]['to'][0] : $mails[0]['to'] ), count( $mails ) . ' emails' );
if ( $mails ) {
	echo '      subject: ' . $mails[0]['subject'] . "\n";
	sdk_agent_check( 'the email names the reason, the calls made and where the call log is', false !== strpos( $mails[0]['message'], 'Reason: ended by an administrator of this site' ) && false !== strpos( $mails[0]['message'], '0 calls' ) && false !== strpos( $mails[0]['message'], 'page=grant-acme-support-access' ) && false !== stripos( $mails[0]['subject'], 'AI agent access' ) );
}
$agent->cron();
$again = array_filter(
	$GLOBALS['sdk_limits_mail'],
	function ( $m ) {
		return false !== strpos( (string) $m['message'], 'SDK-AGENT-MAIL' );
	}
);
sdk_agent_check( 'the email is sent once', 1 === count( $again ) );

// --- Results holding this site's secrets are withheld.
$op = array(
	'output_schema'    => array(
		'type'                 => 'object',
		'additionalProperties' => false,
		'properties'           => array( 'note' => array( 'type' => 'string' ) ),
	),
	'max_output_bytes' => 65536,
);
$leak = Registry::prepare_output( $op, array( 'note' => 'config: ' . AUTH_KEY . ' end' ) );
sdk_agent_check( 'a result holding a salt (AUTH_KEY) is withheld', is_wp_error( $leak ) && 'withheld_secret' === $leak->get_error_code(), is_wp_error( $leak ) ? $leak->get_error_code() : 'returned' );
$leak2 = Registry::prepare_output( $op, array( 'note' => 'salt ' . substr( NONCE_SALT, 0, 20 ) . '...' ) );
echo '      (a 20-character piece of a salt: ' . ( is_wp_error( $leak2 ) ? 'withheld' : 'returned' ) . ")\n";
$fine = Registry::prepare_output( $op, array( 'note' => 'PHP 8.2, WordPress 6.9' ) );
sdk_agent_check( 'an ordinary result is returned', is_array( $fine ) && 'PHP 8.2, WordPress 6.9' === $fine['value']->note );

echo 'cleaned up ' . sdk_agent_cleanup() . " test grants\n";
sdk_agent_summary();
