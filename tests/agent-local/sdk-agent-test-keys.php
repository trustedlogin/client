<?php
/**
 * Test-only: while the option `sdk_agent_test_key_list` exists, answers the
 * vendor signature key list request with the keys stored in it, so a key
 * refresh during a test run never reaches the real vendor. Copied into the
 * customer site's mu-plugins by sdk-agent-run.sh and removed on exit.
 */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false === strpos( urldecode( (string) $url ), '/trustedlogin/v1/signature_keys' ) ) {
		return $pre;
	}
	$keys = get_option( 'sdk_agent_test_key_list' );
	if ( ! is_array( $keys ) ) {
		return $pre;
	}
	update_option( 'sdk_agent_test_key_served', (int) get_option( 'sdk_agent_test_key_served', 0 ) + 1, false );
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'generated_at' => time(), 'keys' => array_values( $keys ) ) ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
	);
}, 5, 3 );
