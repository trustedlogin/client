<?php
/**
 * Helpers for the local agent checks. Run through `wp eval-file` against
 * the local customer site only.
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

/** Mints a grant directly (no link), pinned to $kp. */
function sdk_agent_mint( array $kp, array $ops, array $extra = array() ) {
	$agent = sdk_agent();
	$map   = array();
	foreach ( $ops as $name ) {
		$op           = $agent->registry()->get( $name );
		$map[ $name ] = $op['hash'];
	}
	return $agent->grants()->mint(
		array_merge(
			array(
				'request_id'         => Codec::random_id(),
				'run_ref'            => Codec::random_id(),
				'reference'          => 'SDK-AGENT-TEST',
				'actor_policy'       => 'bot',
				'operations'         => $map,
				'key_id'             => $kp['id'],
				'key_pub'            => $kp['pub_hex'],
				'expires_at'         => time() + 3600,
				'inactivity_seconds' => 3600,
				'created_by'         => 1,
			),
			$extra
		)
	);
}

/** Builds a signed call: array( headers, body ). */
function sdk_agent_sign( array $grant, array $kp, $operation, $input = array(), array $opts = array() ) {
	$body  = isset( $opts['body'] ) ? $opts['body'] : wp_json_encode( array( 'operation' => $operation, 'input' => (object) $input ), JSON_UNESCAPED_SLASHES );
	$actor = isset( $opts['actor'] ) ? $opts['actor'] : array(
		'connector_user' => 12,
		'id'             => 'bot-1',
		'run'            => $grant['run_ref'],
		'type'           => 'bot',
	);
	$actor_b64 = Codec::b64url_encode( Codec::canonical_json( $actor ) );
	$ts        = isset( $opts['ts'] ) ? $opts['ts'] : time();
	$nonce     = isset( $opts['nonce'] ) ? $opts['nonce'] : Codec::random_id();
	$audience  = isset( $opts['audience'] ) ? $opts['audience'] : Codec::site_audience();

	$canonical = implode(
		"\n",
		array( 'TL-AGENT-1', 'POST', $audience, '/trustedlogin/v1/acme-support/agent', '1', $grant['id'], $kp['id'], (string) $ts, $nonce, $operation, $actor_b64, hash( 'sha256', $body ) )
	);
	$secret = isset( $opts['sign_with'] ) ? $opts['sign_with']['secret'] : $kp['secret'];
	$sig    = Codec::b64url_encode( sodium_crypto_sign_detached( $canonical, $secret ) );

	return array(
		array(
			'Content-Type: application/json',
			'X-TL-Grant: ' . $grant['id'],
			'X-TL-Key: ' . $kp['id'],
			'X-TL-Timestamp: ' . $ts,
			'X-TL-Nonce: ' . $nonce,
			'X-TL-Actor: ' . $actor_b64,
			'X-TL-Op: ' . $operation,
			'X-TL-Signature: ' . $sig,
		),
		$body,
	);
}

function sdk_agent_url() {
	return 'https://tl-customer.test/?rest_route=/trustedlogin/v1/acme-support/agent';
}

function sdk_agent_curl( array $signed ) {
	$ch = curl_init( isset( $signed[2] ) ? $signed[2] : sdk_agent_url() );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $signed[1],
			CURLOPT_HTTPHEADER     => $signed[0],
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_SSL_VERIFYPEER => false,
			CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_TIMEOUT        => 40,
		)
	);
	return $ch;
}

/** Sends one signed call over HTTP: array( status, decoded body ). */
function sdk_agent_send( array $signed ) {
	$ch   = sdk_agent_curl( $signed );
	$body = curl_exec( $ch );
	$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );
	return array( $code, json_decode( (string) $body, true ), $body );
}

/** Sends calls concurrently; $during runs after $delay seconds while they are in flight. */
function sdk_agent_send_many( array $signed_list, $during = null, $delay = 0.0 ) {
	$mh      = curl_multi_init();
	$handles = array();
	foreach ( $signed_list as $i => $signed ) {
		$handles[ $i ] = sdk_agent_curl( $signed );
		curl_multi_add_handle( $mh, $handles[ $i ] );
	}
	$start = microtime( true );
	$ran   = false;
	do {
		curl_multi_exec( $mh, $running );
		curl_multi_select( $mh, 0.05 );
		if ( $during && ! $ran && microtime( true ) - $start >= $delay ) {
			$ran = true;
			call_user_func( $during );
		}
	} while ( $running > 0 );
	$out = array();
	foreach ( $handles as $i => $ch ) {
		$out[ $i ] = array( (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ), json_decode( (string) curl_multi_getcontent( $ch ), true ) );
		curl_multi_remove_handle( $mh, $ch );
	}
	curl_multi_close( $mh );
	return $out;
}

function sdk_agent_grant_row( $id ) {
	return sdk_agent()->grants()->get( $id );
}

function sdk_agent_events( $grant_id ) {
	global $wpdb;
	$t = sdk_agent()->storage()->table( 'events' );
	return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE grant_id = %s ORDER BY created_at, kind", $grant_id ), ARRAY_A );
}

function sdk_agent_kinds( $grant_id ) {
	$out = array();
	foreach ( sdk_agent_events( $grant_id ) as $e ) {
		$out[] = $e['kind'] . ( '' !== $e['result_status'] ? '(' . $e['result_status'] . ')' : '' );
	}
	return $out;
}

function sdk_agent_count( $suffix, $grant_id, $where = '1=1' ) {
	global $wpdb;
	$t   = sdk_agent()->storage()->table( $suffix );
	$col = 'grants' === $suffix ? 'id' : 'grant_id';
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$t} WHERE {$col} = %s AND {$where}", $grant_id ) );
}

function sdk_agent_set( $grant_id, array $fields ) {
	global $wpdb;
	$wpdb->update( sdk_agent()->storage()->table( 'grants' ), $fields, array( 'id' => $grant_id ) );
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

/** A Grant Support Access page renderer built from the acme-support config. */
function sdk_agent_form() {
	static $form = null;
	if ( null === $form ) {
		$client = new \TrustedLogin\Client( sdk_agent()->config(), false );
		$admin  = new ReflectionProperty( $client, 'admin' );
		$admin->setAccessible( true );
		$prop = new ReflectionProperty( $admin->getValue( $client ), 'form' );
		$prop->setAccessible( true );
		$form = $prop->getValue( $admin->getValue( $client ) );
	}
	return $form;
}

class SDK_Agent_Redirect extends Exception {
}

/** Posts an agent form to the page handler; returns the redirect URL. */
function sdk_agent_post( array $post ) {
	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_POST                     = array_merge( array( 'tl_agent_ns' => 'acme-support' ), $post );
	$_REQUEST                  = $_POST;
	$cb                        = function ( $location ) {
		throw new SDK_Agent_Redirect( $location );
	};
	add_filter( 'wp_redirect', $cb, 1 );
	$to = '';
	try {
		sdk_agent()->screen()->handle_post();
	} catch ( SDK_Agent_Redirect $r ) {
		$to = $r->getMessage();
	}
	remove_filter( 'wp_redirect', $cb, 1 );
	$_POST = $_REQUEST = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	return $to;
}
