<?php
/**
 * After the browser check: no support login left, every agent grant ended,
 * and the local service stub answered the support-login calls. Then removes
 * the test grants.
 */
require __DIR__ . '/sdk-agent-lib.php';

global $wpdb;
$agent   = sdk_agent();
$config  = $agent->config();
$support = ( new \TrustedLogin\SupportUser( $config, new \TrustedLogin\Logging( $config ) ) )->get_all();
$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT id, status, end_reason, support_id <> '' AS with_support, reference FROM {$agent->storage()->table('grants')} WHERE created_at >= %d ORDER BY created_at", (int) getenv( 'SDK_AGENT_SINCE' ) ), ARRAY_A );
$open    = array_filter( $rows, function ( $r ) { return 'ended' !== $r['status']; } );

sdk_agent_check( 'no support users remain', array() === $support );
sdk_agent_check( 'every agent grant from the run is ended', count( $rows ) >= 2 && array() === $open, wp_json_encode( $rows ) );
echo '      grants: ' . wp_json_encode( $rows ) . "\n";
echo '      local service stub answered: ' . wp_json_encode( array_map( function ( $c ) { return $c['method'] . ' ' . $c['host'] . $c['path']; }, (array) get_option( 'tl_local_saas_stub_calls' ) ) ) . "\n";

$ids = wp_list_pluck( $rows, 'id' );
foreach ( $ids as $id ) {
	foreach ( array( 'events', 'slots', 'admissions' ) as $suffix ) {
		$wpdb->delete( $agent->storage()->table( $suffix ), array( 'grant_id' => $id ) );
	}
	$wpdb->delete( $agent->storage()->table( 'grants' ), array( 'id' => $id ) );
}
sdk_agent_cleanup();
echo 'cleaned up ' . count( $ids ) . " test grants\n";
sdk_agent_summary();
