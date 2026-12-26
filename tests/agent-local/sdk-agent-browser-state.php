<?php
/**
 * Browser check helper: prints support logins and agent grants as JSON.
 * SDK_AGENT_ACTION=shorten first moves the support login and the agent
 * grants that live with it to expire in one day, so an Extend of support
 * access is visible.
 */
require __DIR__ . '/sdk-agent-lib.php';

global $wpdb;
$agent   = sdk_agent();
$config  = $agent->config();
$support = new \TrustedLogin\SupportUser( $config, new \TrustedLogin\Logging( $config ) );
$table   = $agent->storage()->table( 'grants' );

if ( 'shorten' === getenv( 'SDK_AGENT_ACTION' ) ) {
	$soon = time() + DAY_IN_SECONDS;
	foreach ( $support->get_all() as $user ) {
		update_user_option( $user->ID, 'tl_acme-support_expires', $soon );
		$wpdb->update( $table, array( 'expires_at' => $soon ), array( 'support_id' => $support->get_user_identifier( $user ), 'status' => 'active' ) );
	}
}

$users = array();
foreach ( $support->get_all() as $user ) {
	$users[] = array(
		'id'         => $support->get_user_identifier( $user ),
		'expires_at' => (int) $support->get_expiration( $user ),
	);
}

echo wp_json_encode(
	array(
		'support'    => $users,
		'access_key' => (string) ( new \TrustedLogin\SiteAccess( $config, new \TrustedLogin\Logging( $config ) ) )->get_access_key(),
		'grants'     => $wpdb->get_results( "SELECT id, status, end_reason, expires_at, support_id, reference, inactivity_seconds, request_id FROM {$table} WHERE created_at >= " . (int) getenv( 'SDK_AGENT_SINCE' ) . ' ORDER BY created_at', ARRAY_A ),
	)
);
