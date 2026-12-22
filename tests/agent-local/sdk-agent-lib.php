<?php
/**
 * Helpers for the browser check. Run through `wp eval-file` against the
 * local customer site only. The other agent tests are tests/test-agent-*.php.
 */

use TrustedLogin\Agent\Codec;

$GLOBALS['sdk_agent_results'] = array( 'pass' => 0, 'fail' => 0, 'failed' => array() );

function sdk_agent_check( $name, $condition, $detail = '' ) {
	if ( $condition ) {
		$GLOBALS['sdk_agent_results']['pass']++;
		echo "PASS  {$name}\n";
	} else {
		$GLOBALS['sdk_agent_results']['fail']++;
		$GLOBALS['sdk_agent_results']['failed'][] = $name;
		echo "FAIL  {$name}" . ( '' !== $detail ? "  -- {$detail}" : '' ) . "\n";
	}
}

function sdk_agent_summary() {
	$r = $GLOBALS['sdk_agent_results'];
	echo "\n{$r['pass']} passed, {$r['fail']} failed\n";
	if ( $r['failed'] ) {
		echo 'Failed: ' . implode( '; ', $r['failed'] ) . "\n";
		// A failed check fails the run, so sdk-agent-run.sh exits non-zero.
		exit( 1 );
	}
}

/** The agent module of the acme-support client. */
function sdk_agent() {
	static $agent = null;
	if ( null === $agent ) {
		do_action( 'rest_api_init' );
		$routes = rest_get_server()->get_routes();
		$route  = $routes['/trustedlogin/v1/acme-support/agent'][0]['callback'][0];
		$prop   = new ReflectionProperty( $route, 'agent' );
		$prop->setAccessible( true );
		$agent = $prop->getValue( $route );
	}
	return $agent;
}

/** A test Ed25519 keypair. */
function sdk_agent_keypair() {
	$pair = sodium_crypto_sign_keypair();
	$pub  = sodium_crypto_sign_publickey( $pair );
	return array(
		'secret'  => sodium_crypto_sign_secretkey( $pair ),
		'pub'     => $pub,
		'pub_hex' => bin2hex( $pub ),
		'id'      => Codec::key_id( $pub ),
	);
}

/** Puts a key list into the site's cache, as if fetched now. */
function sdk_agent_seed_keys( array $kp, $status = 'active', $generated_at = null ) {
	// What the test-only key responder serves if the route refreshes the list.
	update_option( 'sdk_agent_test_key_list', array( array( 'id' => $kp['id'], 'public_key' => $kp['pub_hex'], 'status' => $status ) ), false );
	sdk_agent()->keys()->store(
		array(
			'generated_at' => null === $generated_at ? time() : $generated_at,
			'keys'         => array(
				$kp['id'] => array(
					'public_key' => $kp['pub_hex'],
					'status'     => $status,
				),
			),
		)
	);
}

/** Removes every grant this run created and the seeded key cache. */
function sdk_agent_cleanup() {
	global $wpdb;
	$s   = sdk_agent()->storage();
	$ids = $wpdb->get_col( "SELECT id FROM {$s->table('grants')} WHERE reference LIKE 'SDK-AGENT-%'" );
	foreach ( $ids as $id ) {
		foreach ( array( 'events', 'slots', 'admissions' ) as $suffix ) {
			$wpdb->delete( $s->table( $suffix ), array( 'grant_id' => $id ) );
		}
		$wpdb->delete( $s->table( 'grants' ), array( 'id' => $id ) );
	}
	$wpdb->delete( $wpdb->options, array( 'option_name' => $s->option( 'keys' ) ) );
	delete_option( 'sdk_agent_test_key_list' );
	delete_option( 'sdk_agent_test_key_served' );
	$wpdb->update( $wpdb->options, array( 'option_value' => '0' ), array( 'option_name' => $s->option( 'keyfetch' ) ) );
	return count( $ids );
}
