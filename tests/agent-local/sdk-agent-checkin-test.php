<?php
/**
 * Agent runs on a grant made with support access check in with the service
 * once per run, from this site, as a support login does, so the service
 * counts the login it held when the vendor read this site's envelope.
 * Service API calls are answered by the site's tl-local-saas-stub.php, which
 * models the Worker's holds and check-ins.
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

/** An option as the web requests left it, read past this process's cache. */
function sdk_checkin_option( $name ) {
	global $wpdb;
	$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) );
	$value = null === $raw ? array() : maybe_unserialize( $raw );
	return is_array( $value ) ? $value : array();
}

/** Writes an option for the web requests to read, past this process's cache. */
function sdk_checkin_write( $name, $value ) {
	global $wpdb;
	$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	if ( null !== $value ) {
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => $name,
				'option_value' => maybe_serialize( $value ),
				'autoload'     => 'no',
			)
		);
	}
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}

/** Clears the stub's check-in state. */
function sdk_checkin_reset() {
	foreach ( array( 'tl_local_saas_checkins', 'tl_local_saas_logins', 'tl_local_saas_holds', 'tl_local_saas_checkin_fail' ) as $name ) {
		sdk_checkin_write( $name, null );
	}
}

/** Holds one login for a secret id, as the vendor's get-envelope does. */
function sdk_checkin_hold( $secret_id ) {
	$holds = sdk_checkin_option( 'tl_local_saas_holds' );
	$max   = 0;
	foreach ( $holds as $hold ) {
		$max = max( $max, (int) $hold['id'] );
	}
	$holds[] = array(
		'id'         => $max + 1,
		'secret_id'  => $secret_id,
		'user_name'  => 'Test bot',
		'created_at' => time(),
		'expires_at' => time() + HOUR_IN_SECONDS,
	);
	sdk_checkin_write( 'tl_local_saas_holds', $holds );
}

/** Check-in events of a grant for a run. */
function sdk_checkin_events( $grant_id, $run ) {
	$out = array();
	foreach ( sdk_agent_events( $grant_id ) as $event ) {
		if ( 'checkin' === $event['kind'] && $run === $event['run_id'] ) {
			$out[] = $event;
		}
	}
	return $out;
}

$stub     = WPMU_PLUGIN_DIR . '/tl-local-saas-stub.php';
$modelled = file_exists( $stub ) && false !== strpos( (string) file_get_contents( $stub ), 'verify-identifier' );
sdk_agent_check( 'local service stub models holds and check-ins', $modelled );
if ( ! $modelled ) {
	sdk_agent_summary();
	return;
}

$kp = sdk_agent_keypair();
sdk_agent_seed_keys( $kp );

$box = sodium_crypto_box_keypair();
add_filter( 'trustedlogin/acme-support/vendor_public_key', function () use ( $box ) {
	return bin2hex( sodium_crypto_box_publickey( $box ) );
} );
class SDK_Checkin_Capture implements Delivery {
	public function deliver( string $ns, string $sealed ) {
		return true;
	}
}
add_filter( 'trustedlogin/acme-support/agent/delivery', function () {
	return new SDK_Checkin_Capture();
} );

$client  = new \TrustedLogin\Client( $agent->config(), false );
$support = new \TrustedLogin\SupportUser( $agent->config(), new \TrustedLogin\Logging( $agent->config() ) );
foreach ( $support->get_all() as $old ) {
	$client->revoke_access( $support->get_user_identifier( $old ) );
}

$_POST    = array(
	'_nonce'   => wp_create_nonce( 'tl_nonce-' . get_current_user_id() ),
	'tl_agent' => array(
		'enabled'    => '1',
		'operations' => array( 'tl-environment' ),
		'inactivity' => (string) DAY_IN_SECONDS,
	),
);
$_REQUEST = $_POST;
add_filter( 'wp_doing_ajax', '__return_true' );
$created = $client->grant_access();
remove_filter( 'wp_doing_ajax', '__return_true' );
$_POST = $_REQUEST = array();

$sid    = (string) $support->get_user_identifier( $support->get_first() );
$row    = $agent->grants()->open_for_support( $sid );
$secret = $support->get_secret_id( $sid );
sdk_agent_check( 'support access with agent access, and its secret id', ! is_wp_error( $created ) && is_array( $row ) && is_string( $secret ) && '' !== $secret, is_wp_error( $created ) ? $created->get_error_message() : '' );
if ( ! is_array( $row ) || ! is_string( $secret ) ) {
	sdk_agent_summary();
	return;
}

$type = 'any' === $row['actor_policy'] ? 'bot' : $row['actor_policy'];
$sign = function ( $run, $operation = 'tl-environment', $input = array() ) use ( $row, $kp, $type ) {
	return sdk_agent_sign(
		$row,
		$kp,
		$operation,
		$input,
		array(
			'actor' => array(
				'approved_by'    => 'Vendor Admin',
				'connector_user' => 12,
				'id'             => 'bot-1',
				'run'            => $run,
				'type'           => $type,
			),
		)
	);
};
$ok = function ( array $sent ) {
	return 200 === $sent[0] && is_array( $sent[1] ) && true === $sent[1]['ok'];
};

// Run A: the vendor's envelope read held one login; three calls follow.
sdk_checkin_reset();
sdk_checkin_hold( $secret );
$ra   = Codec::random_id();
$sent = array( sdk_agent_send( $sign( $ra ) ), sdk_agent_send( $sign( $ra ) ), sdk_agent_send( $sign( $ra ) ) );
sdk_agent_check( 'three calls of a run all work', $ok( $sent[0] ) && $ok( $sent[1] ) && $ok( $sent[2] ), wp_json_encode( array( $sent[0][0], $sent[0][1], $sent[2][0] ) ) );
$checkins = sdk_checkin_option( 'tl_local_saas_checkins' );
sdk_agent_check( 'the run checked in once, for its secret id', 1 === count( $checkins ) && $secret === $checkins[0]['secret_id'], wp_json_encode( $checkins ) );
$body = $checkins ? $checkins[0]['body'] : array();
sdk_agent_check(
	'the check-in body passes the service rules: timestamp, user agent, IP, site URL',
	$checkins && 204 === $checkins[0]['status'] && array() === $checkins[0]['errors']
		&& is_int( $body['timestamp'] ) && abs( $body['timestamp'] - time() ) < 120
		&& is_string( $body['user_agent'] ) && '' !== $body['user_agent'] && strlen( $body['user_agent'] ) <= 255
		&& array_key_exists( 'user_ip', $body ) && ( null === $body['user_ip'] || '' === $body['user_ip'] || false !== filter_var( $body['user_ip'], FILTER_VALIDATE_IP ) )
		&& get_site_url() === $body['site_url'],
	wp_json_encode( $body )
);
sdk_agent_check( 'the service counted one support login and the hold is gone', 1 === count( sdk_checkin_option( 'tl_local_saas_logins' ) ) && array() === sdk_checkin_option( 'tl_local_saas_holds' ) );
$events = sdk_checkin_events( $row['id'], $ra );
sdk_agent_check( 'the call log shows one check-in for the run', 1 === count( $events ) );
sdk_agent_check( 'the check-in row names who approved the bot, as the call rows do', $events && 'Vendor Admin' === $events[0]['actor_approved_by'], $events ? wp_json_encode( array( $events[0]['actor_type'], $events[0]['actor_approved_by'] ) ) : '' );

// Run B: a later run on the same grant, after another envelope read.
sdk_checkin_hold( $secret );
$rb   = Codec::random_id();
$sent = array( sdk_agent_send( $sign( $rb ) ), sdk_agent_send( $sign( $rb ) ) );
sdk_agent_check( 'a later run checks in once more, and counts one more login', $ok( $sent[0] ) && $ok( $sent[1] ) && 2 === count( sdk_checkin_option( 'tl_local_saas_checkins' ) ) && 2 === count( sdk_checkin_option( 'tl_local_saas_logins' ) ) );

// Run C: three first calls at once check in once.
sdk_checkin_hold( $secret );
$rc   = Codec::random_id();
$many = sdk_agent_send_many( array( $sign( $rc ), $sign( $rc ), $sign( $rc ) ) );
$oks  = 0;
$bad  = array();
foreach ( $many as $one ) {
	if ( $ok( $one ) ) {
		++$oks;
	} elseif ( 429 !== $one[0] || 'busy' !== ( $one[1]['code'] ?? '' ) ) {
		$bad[] = $one;
	}
}
sdk_agent_check( 'three first calls at once: one check-in, the rest work or are busy', $oks >= 1 && array() === $bad && 3 === count( sdk_checkin_option( 'tl_local_saas_checkins' ) ) && 3 === count( sdk_checkin_option( 'tl_local_saas_logins' ) ), wp_json_encode( $many ) );

// Run D: while the service cannot be reached, the run's calls are refused and nothing runs.
sdk_checkin_hold( $secret );
sdk_checkin_write( 'tl_local_saas_checkin_fail', 503 );
$rd      = Codec::random_id();
$refused = sdk_agent_send( $sign( $rd ) );
sdk_agent_check( 'a failed check-in refuses the call (503 checkin_failed)', 503 === $refused[0] && 'checkin_failed' === ( $refused[1]['code'] ?? '' ), wp_json_encode( $refused ) );
sdk_agent_check( 'and the operation did not run', 0 === sdk_agent_count( 'events', $row['id'], $wpdb->prepare( "kind IN ('intent','outcome') AND run_id = %s", $rd ) ) );
sdk_agent_check( 'nothing counted and the hold waits', 3 === count( sdk_checkin_option( 'tl_local_saas_logins' ) ) && 1 === count( sdk_checkin_option( 'tl_local_saas_holds' ) ) );
sdk_checkin_write( 'tl_local_saas_checkin_fail', null );
$after = array( sdk_agent_send( $sign( $rd ) ), sdk_agent_send( $sign( $rd ) ) );
sdk_agent_check( 'once the service answers, the next call checks in and works; the one after does not check in again', $ok( $after[0] ) && $ok( $after[1] ) && 5 === count( sdk_checkin_option( 'tl_local_saas_checkins' ) ) && 4 === count( sdk_checkin_option( 'tl_local_saas_logins' ) ), wp_json_encode( $after ) );

// A request-link grant made during support access: the vendor read no envelope for it, so no check-in.
$link = $agent->grant(
	array(
		'operations' => array( 'tl-environment' ),
		'request_id' => Codec::random_id(),
		'run_ref'    => Codec::random_id(),
		'reference'  => 'SDK-AGENT-CHECKIN',
		'actor_type' => 'bot',
		'key_id'     => $kp['id'],
		'key_pub'    => $kp['pub_hex'],
	),
	array( 'tl-environment' ),
	DAY_IN_SECONDS
);
$linked = is_array( $link ) ? sdk_agent_send( sdk_agent_sign( $link, $kp, 'tl-environment' ) ) : array( 0, null );
sdk_agent_check( 'a request-link grant does not check in, even during support access', is_array( $link ) && '' !== (string) $link['support_id'] && $ok( $linked ) && 5 === count( sdk_checkin_option( 'tl_local_saas_checkins' ) ), wp_json_encode( $linked ) );

// The vendor's end does not check in.
$re  = Codec::random_id();
$end = sdk_agent_send( $sign( $re, 'end', array( 'reason' => 'test' ) ) );
sdk_agent_check( 'the vendor end does not check in', 200 === $end[0] && 5 === count( sdk_checkin_option( 'tl_local_saas_checkins' ) ), wp_json_encode( $end ) );

// Cleanup.
$client->revoke_access( 'all' );
$ids = $wpdb->get_col( "SELECT id FROM {$agent->storage()->table('grants')} WHERE reference = '' OR reference = 'SDK-AGENT-CHECKIN'" );
foreach ( $ids as $id ) {
	foreach ( array( 'events', 'slots', 'admissions' ) as $suffix ) {
		$wpdb->delete( $agent->storage()->table( $suffix ), array( 'grant_id' => $id ) );
	}
	$wpdb->delete( $agent->storage()->table( 'grants' ), array( 'id' => $id ) );
}
sdk_checkin_reset();
echo 'cleaned up ' . ( count( $ids ) + sdk_agent_cleanup() ) . " test grants\n";
sdk_agent_summary();
