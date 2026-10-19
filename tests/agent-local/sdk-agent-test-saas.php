<?php
/**
 * Test-only: answers TrustedLogin service API requests locally with a
 * success response, so the support-login flow can run on the local test
 * site without contacting the service. Copied into the customer site's
 * mu-plugins by sdk-agent-run.sh for the browser check, removed on exit.
 */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( 0 !== strpos( (string) $url, 'https://app.trustedlogin.com/' ) ) {
		return $pre;
	}
	$log   = (array) get_option( 'sdk_agent_test_saas_calls', array() );
	$log[] = ( isset( $args['method'] ) ? $args['method'] : 'GET' ) . ' ' . wp_parse_url( $url, PHP_URL_PATH );
	update_option( 'sdk_agent_test_saas_calls', $log, false );
	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( array( 'success' => true ) ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
	);
}, 5, 3 );
