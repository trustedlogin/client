<?php
/**
 * Test-only operations for the local agent checks. Copied into the customer
 * site's mu-plugins for the length of a run, then removed.
 */
add_action( 'trustedlogin/acme-support/agent/register_operations', function ( $registrar ) {
	$out = function ( $props ) {
		return array( 'type' => 'object', 'additionalProperties' => false, 'properties' => $props );
	};
	$yes = function () {
		return true;
	};

	$registrar->add( 'sdk-test-write', array(
		'label'         => 'Test: writes an option',
		'input_schema'  => array(),
		'output_schema' => $out( array( 'wrote' => array( 'type' => 'boolean' ) ) ),
		'permission'    => $yes,
		'execute'       => function () {
			global $wpdb;
			$r = $wpdb->query( "UPDATE {$wpdb->options} SET option_value = 'written' WHERE option_name = 'sdk_agent_canary'" );
			return array( 'wrote' => (bool) $r );
		},
	) );

	$registrar->add( 'sdk-test-slow', array(
		'label'         => 'Test: sleeps',
		'input_schema'  => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array( 'seconds' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => 12, 'default' => 1 ) ),
		),
		'output_schema' => $out( array( 'slept' => array( 'type' => 'integer' ) ) ),
		'permission'    => $yes,
		'execute'       => function ( $grant, $input ) {
			sleep( (int) $input['seconds'] );
			return array( 'slept' => (int) $input['seconds'] );
		},
		'deadline_seconds' => 15,
	) );

	$registrar->add( 'sdk-test-mail', array(
		'label'         => 'Test: tries mail and HTTP',
		'input_schema'  => array(),
		'output_schema' => $out( array( 'mail' => array( 'type' => 'boolean' ), 'http_blocked' => array( 'type' => 'boolean' ) ) ),
		'permission'    => $yes,
		'execute'       => function () {
			$mail = wp_mail( 'nobody@example.com', 'x', 'y' );
			$http = wp_remote_get( 'https://tl-vendor.test/' );
			return array( 'mail' => (bool) $mail, 'http_blocked' => is_wp_error( $http ) );
		},
	) );
} );
