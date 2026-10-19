<?php
/**
 * After the browser check: support users and the agent grant for the
 * browser link, read from the database. Then removes the test grants.
 */
require __DIR__ . '/sdk-agent-lib.php';

global $wpdb;
$request_id = getenv( 'SDK_AGENT_REQUEST_ID' );
$row        = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, end_reason, reference FROM " . sdk_agent()->storage()->table( 'grants' ) . " WHERE request_id = %s", $request_id ), ARRAY_A );
$config     = sdk_agent()->config();
$support    = wp_list_pluck( ( new \TrustedLogin\SupportUser( $config, new \TrustedLogin\Logging( $config ) ) )->get_all(), 'ID' );

sdk_agent_check( 'agent grant from the browser link exists and is ended', is_array( $row ) && 'ended' === $row['status'], wp_json_encode( $row ) );
sdk_agent_check( 'no support users remain', array() === $support, wp_json_encode( $support ) );
echo '      grant: ' . wp_json_encode( $row ) . "\n";
echo '      end events: ' . implode( ',', sdk_agent_kinds( $row['id'] ) ) . "\n";
echo '      local service stub answered: ' . wp_json_encode( get_option( 'sdk_agent_test_saas_calls' ) ) . "\n";
delete_option( 'sdk_agent_test_saas_calls' );
echo 'cleaned up ' . sdk_agent_cleanup() . " test grants\n";
sdk_agent_summary();
