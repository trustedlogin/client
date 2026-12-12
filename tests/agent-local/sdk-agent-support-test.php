<?php
/**
 * Agent access chosen with support access: one grant lives with the support
 * login, lasts at most 72 hours, and ends with it on every path that removes
 * it. Service API calls are answered by the site's tl-local-saas-stub.php.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Delivery;

global $wpdb;

$agent = sdk_agent();
$agent->storage()->install( true );
sdk_agent_cleanup();
wp_set_current_user( 1 );
$_SERVER['HTTPS'] = 'on'; // The site is served over HTTPS; wp-cli is not.

$stub = WPMU_PLUGIN_DIR . '/tl-local-saas-stub.php';
sdk_agent_check( 'local service stub is installed', file_exists( $stub ) );
$probe = wp_remote_get( 'https://app.trustedlogin.com/' );
sdk_agent_check( 'a request to app.trustedlogin.com is refused', is_wp_error( $probe ) && 'tl_local_saas_stub' === $probe->get_error_code(), is_wp_error( $probe ) ? $probe->get_error_message() : 'answered' );
if ( ! file_exists( $stub ) || ! is_wp_error( $probe ) ) {
	sdk_agent_summary();
	return;
}

$nullable = $wpdb->get_col( $wpdb->prepare( "SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME IN ('request_id','run_ref') AND IS_NULLABLE = 'YES'", $agent->storage()->table( 'grants' ) ) );
sort( $nullable );
sdk_agent_check( 'request_id and run_ref allow NULL', array( 'request_id', 'run_ref' ) === $nullable, wp_json_encode( $nullable ) );

$kp = sdk_agent_keypair();
sdk_agent_seed_keys( $kp );

$box = sodium_crypto_box_keypair();
add_filter( 'trustedlogin/acme-support/vendor_public_key', function () use ( $box ) {
	return bin2hex( sodium_crypto_box_publickey( $box ) );
} );
class SDK_Support_Capture implements Delivery {
	public $sent = array();
	public function deliver( string $ns, string $sealed ) {
		$this->sent[] = $sealed;
		return true;
	}
}
$capture = new SDK_Support_Capture();
add_filter( 'trustedlogin/acme-support/agent/delivery', function () use ( $capture ) {
	return $capture;
} );

$client  = new \TrustedLogin\Client( $agent->config(), false );
$support = new \TrustedLogin\SupportUser( $agent->config(), new \TrustedLogin\Logging( $agent->config() ) );

foreach ( $support->get_all() as $old ) {
	$client->revoke_access( $support->get_user_identifier( $old ) );
}

/** Grant on the Grant form with the agent box ticked; returns the new agent grant row. */
function sdk_support_grant( $client, $agent, array $operations = array( 'tl-environment', 'tl-plugins' ), $inactivity = DAY_IN_SECONDS ) {
	$_POST = array(
		'_nonce'   => wp_create_nonce( 'tl_nonce-' . get_current_user_id() ),
		'tl_agent' => array(
			'enabled'    => '1',
			'operations' => $operations,
			'inactivity' => (string) $inactivity,
		),
	);
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true' );
	$created = $client->grant_access();
	remove_filter( 'wp_doing_ajax', '__return_true' );
	$_POST = $_REQUEST = array();
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	$support = new \TrustedLogin\SupportUser( $agent->config(), new \TrustedLogin\Logging( $agent->config() ) );
	$row     = $agent->grants()->open_for_support( (string) $support->get_user_identifier( $support->get_first() ) );
	return $row ? $row : new WP_Error( 'no_agent_grant', 'no open agent grant for the support login' );
}

$row = sdk_support_grant( $client, $agent );
sdk_agent_check( 'support access and agent grant created together', is_array( $row ) && 'active' === $row['status'], is_wp_error( $row ) ? $row->get_error_code() . ' ' . $row->get_error_message() : '' );
if ( ! is_array( $row ) ) {
	sdk_agent_summary();
	return;
}
$user = $support->get_first();
$sid  = $support->get_user_identifier( $user );
sdk_agent_check( 'agent grant lives with the support login', $sid === $row['support_id'] );
sdk_agent_check( 'agent access lasts 72 hours, less than the week of support access', (int) $row['expires_at'] <= time() + 72 * HOUR_IN_SECONDS && (int) $row['expires_at'] > time() + 71 * HOUR_IN_SECONDS && (int) $support->get_expiration( $user ) > (int) $row['expires_at'], wp_json_encode( array( $row['expires_at'], $support->get_expiration( $user ) ) ) );
sdk_agent_check( 'no request id or run reference (NULL), pinned active key, inactivity 24 hours', null === $row['request_id'] && null === $row['run_ref'] && $kp['id'] === $row['key_id'] && 86400 === (int) $row['inactivity_seconds'] );

sdk_agent_check( 'no handle delivered directly; it travels in the envelope', array() === $capture->sent );

// A second grant with an empty request id is allowed (NULL in the unique column); it replaces the first.
$second = sdk_support_grant( $client, $agent, array( 'tl-environment' ), HOUR_IN_SECONDS );
sdk_agent_check( 'a second grant without a request id is allowed, and replaces the first', is_array( $second ) && $second['id'] !== $row['id'] && 'replaced' === sdk_agent_grant_row( $row['id'] )['end_reason'], is_wp_error( $second ) ? $second->get_error_message() : '' );

// Extend support access: the agent grant keeps its own expiry.
$before   = (int) sdk_agent_grant_row( $second['id'] )['expires_at'];
$extended = $client->grant_access();
sdk_agent_check( 'extending support access leaves the agent expiry alone', ! is_wp_error( $extended ) && $before === (int) sdk_agent_grant_row( $second['id'] )['expires_at'] );
$row = $second;

// Revoking support access ends it.
$client->revoke_access( $sid );
sdk_agent_check( 'revoking support access ends the agent grants (support access ended)', 'ended' === sdk_agent_grant_row( $row['id'] )['status'] && 'support access ended' === sdk_agent_grant_row( $row['id'] )['end_reason'] && 'ended' === sdk_agent_grant_row( $second['id'] )['status'] );
sdk_agent_check( 'end event recorded', in_array( 'end(support access ended)', sdk_agent_kinds( $row['id'] ), true ) );

// Revoke all (the revoke link's action).
$row2 = sdk_support_grant( $client, $agent );
do_action( 'trustedlogin/acme-support/access/revoke', 'all' );
sdk_agent_check( 'Revoke all deletes support access and ends the agent grant', null === $support->get_first() && 'ended' === sdk_agent_grant_row( $row2['id'] )['status'] );

// Support expiry through the cron sweep.
$row3 = sdk_support_grant( $client, $agent );
$u3   = $support->get_first();
update_user_option( $u3->ID, 'tl_acme-support_expires', time() - 60 );
// The sweep skips logins registered within its grace period.
$wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ), array( 'ID' => $u3->ID ) );
clean_user_cache( $u3->ID );
( new \TrustedLogin\Cron( $agent->config(), new \TrustedLogin\Logging( $agent->config() ) ) )->reconcile();
sdk_agent_check( 'support expiry (cron sweep) ends the agent grant', null === $support->get_first() && 'support access ended' === sdk_agent_grant_row( $row3['id'] )['end_reason'] );

// Support expiry through the scheduled single revoke event.
$row4 = sdk_support_grant( $client, $agent );
$sid4 = $support->get_user_identifier( $support->get_first() );
do_action( 'trustedlogin/acme-support/access/revoke', $sid4 );
sdk_agent_check( 'scheduled expiry revoke ends the agent grant', 'ended' === sdk_agent_grant_row( $row4['id'] )['status'] );

// Deleting the support user from the Users screen.
$row5 = sdk_support_grant( $client, $agent );
require_once ABSPATH . 'wp-admin/includes/user.php';
wp_delete_user( $support->get_first()->ID );
sdk_agent_check( 'deleting the support user ends the agent grant', 'ended' === sdk_agent_grant_row( $row5['id'] )['status'] );

// A request-link grant made while support access is active lives with it, for at most 72 hours.
$row6 = sdk_support_grant( $client, $agent );
$exp6 = min( (int) $support->get_expiration( $support->get_first() ), time() + 72 * HOUR_IN_SECONDS );
$link = array(
	'operations' => array( 'tl-environment' ),
	'request_id' => Codec::random_id(),
	'run_ref'    => Codec::random_id(),
	'reference'  => 'SDK-AGENT-SUPPORT',
	'actor_type' => 'bot',
	'key_id'     => $kp['id'],
	'key_pub'    => $kp['pub_hex'],
);
$lg = $agent->grant( $link, array( 'tl-environment' ), DAY_IN_SECONDS );
sdk_agent_check( 'request-link grant during support access lives with it, for at most 72 hours', is_array( $lg ) && abs( (int) $lg['expires_at'] - $exp6 ) <= 2 && $lg['support_id'] === $support->get_user_identifier( $support->get_first() ) );
$client->revoke_access( 'all' );
sdk_agent_check( 'and ends with it', 'ended' === sdk_agent_grant_row( $lg['id'] )['status'] );

// Cleanup: grants created here have no SDK-AGENT reference.
$ids = $wpdb->get_col( "SELECT id FROM {$agent->storage()->table('grants')} WHERE reference = '' OR reference = 'SDK-AGENT-SUPPORT'" );
foreach ( $ids as $id ) {
	foreach ( array( 'events', 'slots', 'admissions' ) as $suffix ) {
		$wpdb->delete( $agent->storage()->table( $suffix ), array( 'grant_id' => $id ) );
	}
	$wpdb->delete( $agent->storage()->table( 'grants' ), array( 'id' => $id ) );
}
echo 'cleaned up ' . ( count( $ids ) + sdk_agent_cleanup() ) . " test grants\n";
sdk_agent_summary();
