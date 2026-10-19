<?php
/**
 * Agent access chosen with support access: one grant lives with the support
 * login, follows its expiry, and ends with it on every path that removes it.
 * Service API calls are answered by the site's tl-local-saas-stub.php.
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

function sdk_support_grant( $client, $agent ) {
	$created = $client->grant_access();
	if ( is_wp_error( $created ) ) {
		return $created;
	}
	return $agent->grant_with_support( array( 'tl-environment', 'tl-plugins' ), DAY_IN_SECONDS );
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
sdk_agent_check( 'agent expiry equals support expiry', (int) $row['expires_at'] === (int) $support->get_expiration( $user ), wp_json_encode( array( $row['expires_at'], $support->get_expiration( $user ) ) ) );
sdk_agent_check( 'no request id or run reference (NULL), pinned active key, inactivity 24 hours', null === $row['request_id'] && null === $row['run_ref'] && $kp['id'] === $row['key_id'] && 86400 === (int) $row['inactivity_seconds'] );

$doc = json_decode( (string) sodium_crypto_box_seal_open( end( $capture->sent ), $box ), true );
$key = $agent->access_key();
sdk_agent_check( 'delivered handle carries access_key_hash = SHA-256 of the access key shown on the page', is_array( $doc ) && hash( 'sha256', $key ) === $doc['access_key_hash'] && '' === $doc['request_id'] && '' === $doc['run_ref'] && $row['id'] === $doc['grant_id'] );
sdk_agent_check( 'delivered handle fields', array( 'access_key_hash', 'audience', 'blog_id', 'expires_at', 'grant_id', 'inactivity_seconds', 'key_id', 'ns', 'operations', 'request_id', 'run_ref', 'v' ) === array_keys( $doc ), implode( ',', array_keys( (array) $doc ) ) );
echo '      access key shown: ' . $key . "\n";
echo '      access_key_hash:  ' . $doc['access_key_hash'] . "\n";

// Two grants with empty request ids coexist (NULL in the unique column).
$second = $agent->grant_with_support( array( 'tl-environment' ), HOUR_IN_SECONDS );
sdk_agent_check( 'a second grant without a request id is allowed', is_array( $second ), is_wp_error( $second ) ? $second->get_error_message() : '' );

// Extend support access: the agent grant follows.
sdk_agent_set( $row['id'], array( 'expires_at' => (int) $row['expires_at'] - 3600 ) );
update_user_option( $user->ID, 'tl_acme-support_expires', time() + 3 * DAY_IN_SECONDS );
$extended = $client->grant_access();
$after    = sdk_agent_grant_row( $row['id'] );
$new_exp  = (int) $support->get_expiration( $support->get_first() );
sdk_agent_check( 'extending support access moves the agent expiry to the new support expiry', ! is_wp_error( $extended ) && (int) $after['expires_at'] === $new_exp, wp_json_encode( array( is_wp_error( $extended ) ? $extended->get_error_code() : 'ok', $after['expires_at'], $new_exp ) ) );
sdk_agent_check( 'extend recorded', in_array( 'extend(support access extended)', sdk_agent_kinds( $row['id'] ), true ) );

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

// A request-link grant made while support access is active follows it.
$row6 = sdk_support_grant( $client, $agent );
$exp6 = (int) $support->get_expiration( $support->get_first() );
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
sdk_agent_check( 'request-link grant during support access uses the support expiry', is_array( $lg ) && (int) $lg['expires_at'] === $exp6 && $lg['support_id'] === $support->get_user_identifier( $support->get_first() ) );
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
