<?php
/**
 * Link check, consent screen, grant mint and delivery, customer controls,
 * capability mapping and uninstall. In-process; the key list and the vendor
 * encryption key are served by a pre_http_request filter inside this run.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Delivery;
use TrustedLogin\Agent\Link;
use TrustedLogin\Agent\UnavailableDelivery;

global $wpdb;

$agent = sdk_agent();
$agent->storage()->install( true );
sdk_agent_cleanup();

// This run stubs the vendor encryption key fetch, and the SDK caches what it
// fetches. Save the cached row now and put it back when the run ends, even
// on a fatal error, so a real Grant afterwards seals to the real key.
$GLOBALS['sdk_vendor_key_option'] = 'tl_acme-support_vendor_public_key';
$GLOBALS['sdk_vendor_key_before'] = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $GLOBALS['sdk_vendor_key_option'] ), ARRAY_A );
function sdk_restore_vendor_key() {
	global $wpdb;
	$name   = $GLOBALS['sdk_vendor_key_option'];
	$before = $GLOBALS['sdk_vendor_key_before'];
	if ( null === $before ) {
		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );
	} else {
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, %s) ON DUPLICATE KEY UPDATE option_value = VALUES(option_value), autoload = VALUES(autoload)", $name, $before['option_value'], $before['autoload'] ) );
	}
	wp_cache_delete( $name, 'options' );
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'notoptions', 'options' );
}
register_shutdown_function( 'sdk_restore_vendor_key' );
echo '      (vendor key option before: ' . ( null === $GLOBALS['sdk_vendor_key_before'] ? 'absent' : $GLOBALS['sdk_vendor_key_before']['option_value'] ) . ")\n";

$kp      = sdk_agent_keypair();
$retired = sdk_agent_keypair();
$box     = sodium_crypto_box_keypair();
$box_pub = bin2hex( sodium_crypto_box_publickey( $box ) );

$GLOBALS['sdk_key_fetches'] = 0;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $kp, $retired, $box_pub ) {
	if ( false !== strpos( $url, 'tl-vendor.test' ) && false !== strpos( urldecode( $url ), '/trustedlogin/v1/signature_keys' ) ) {
		$GLOBALS['sdk_key_fetches']++;
		$GLOBALS['sdk_key_fetch_ua'] = $args['user-agent'];
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array(
				'generated_at' => time(),
				'keys'         => array(
					array( 'id' => $kp['id'], 'public_key' => $kp['pub_hex'], 'status' => 'active' ),
					array( 'id' => $retired['id'], 'public_key' => $retired['pub_hex'], 'status' => 'retired' ),
				),
			) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}
	if ( false !== strpos( $url, 'tl-vendor.test' ) && false !== strpos( urldecode( $url ), '/trustedlogin/v1/public_key' ) ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( array( 'publicKey' => $box_pub ) ), 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array() );
	}
	return $pre;
}, 10, 3 );
add_filter( 'trustedlogin/acme-support/vendor_public_key', function () use ( $box_pub ) {
	return $box_pub;
} );

class SDK_Capture_Delivery implements Delivery {
	public $sent = array();
	public $fail = false;
	public function deliver( string $ns, string $sealed ) {
		$this->sent[] = array( $ns, $sealed );
		return $this->fail ? new WP_Error( 'delivery_failed', 'x' ) : true;
	}
}
$capture = new SDK_Capture_Delivery();
add_filter( 'trustedlogin/acme-support/agent/delivery', function () use ( $capture ) {
	return $capture;
} );

function sdk_link( array $kp, array $over = array() ) {
	$payload = array_merge( array(
		'actor_type'       => 'bot',
		'audience'         => Codec::site_audience(),
		'duration_minutes' => 60,
		'expires_at'       => time() + 3600,
		'key_id'           => $kp['id'],
		'ns'               => 'acme-support',
		'operations'       => array( 'tl-environment', 'tl-plugins', 'tl-php-errors', 'get-settings' ),
		'reason'           => 'Customer reports the settings page is blank',
		'reference'        => 'SDK-AGENT-LINK',
		'request_id'       => Codec::random_id(),
		'run_ref'          => Codec::random_id(),
		'v'                => 1,
		'vendor_website'   => 'https://tl-vendor.test',
	), $over );
	$req = Codec::b64url_encode( Codec::canonical_json( $payload ) );
	$sig = Codec::b64url_encode( sodium_crypto_sign_detached( "TL-AGENT-LINK-1\n" . $req, $kp['secret'] ) );
	return array( $req, $sig, $payload );
}

$list = $agent->keys()->fetch();
sdk_agent_check( 'key list fetched with the SDK user agent', is_array( $list ) && 0 === strpos( (string) $GLOBALS['sdk_key_fetch_ua'], 'TrustedLogin-SDK/' ), is_wp_error( $list ) ? $list->get_error_message() : '' );
$now = time();

list( $req, $sig, $payload ) = sdk_link( $kp );
$ok = Link::verify( $agent, $req, $sig, $list, $now );
sdk_agent_check( 'valid link verifies', is_array( $ok ) && $ok['key_pub'] === $kp['pub_hex'], is_wp_error( $ok ) ? $ok->get_error_message() : '' );

list( $r2, $s2 ) = sdk_link( $kp, array( 'audience' => 'https://staging.example.com' ) );
$bad = Link::verify( $agent, $r2, $s2, $list, $now );
sdk_agent_check( 'link for another site refused, naming that site', is_wp_error( $bad ) && false !== strpos( $bad->get_error_message(), 'https://staging.example.com' ) );
list( $r2, $s2 ) = sdk_link( $kp, array( 'expires_at' => $now - 1 ) );
sdk_agent_check( 'expired link refused', 'link_expired' === Link::verify( $agent, $r2, $s2, $list, $now )->get_error_code() );
list( $r2, $s2 ) = sdk_link( $kp, array( 'expires_at' => $now + 3 * DAY_IN_SECONDS ) );
sdk_agent_check( 'link expiring more than 24 hours out refused', is_wp_error( Link::verify( $agent, $r2, $s2, $list, $now ) ) );
list( $r2, $s2 ) = sdk_link( $kp, array( 'operations' => array( 'tl-environment', 'drop-tables' ) ) );
sdk_agent_check( 'link naming an unregistered operation refused', 'link_operation' === Link::verify( $agent, $r2, $s2, $list, $now )->get_error_code() );
list( $r2, $s2 ) = sdk_link( $kp, array( 'ns' => 'other-vendor' ) );
sdk_agent_check( 'link for another namespace refused', is_wp_error( Link::verify( $agent, $r2, $s2, $list, $now ) ) );
list( $r2, $s2 ) = sdk_link( $retired, array( 'key_id' => $retired['id'] ) );
sdk_agent_check( 'link signed with a retired key refused', is_wp_error( Link::verify( $agent, $r2, $s2, $list, $now ) ) );
$stranger = sdk_agent_keypair();
list( $r2, $s2 ) = sdk_link( $stranger, array( 'key_id' => $kp['id'] ) );
sdk_agent_check( 'link signed by an unlisted key refused', is_wp_error( Link::verify( $agent, $r2, $s2, $list, $now ) ) );
$tampered = Codec::b64url_encode( Codec::canonical_json( array_merge( $payload, array( 'operations' => array( 'tl-php-errors' ) ) ) ) );
sdk_agent_check( 'tampered link refused', is_wp_error( Link::verify( $agent, $tampered, $sig, $list, $now ) ) );

// --- consent screen.
wp_set_current_user( 1 );
$admin_prop = new ReflectionProperty( $agent, 'admin' );
$admin_prop->setAccessible( true );
$page = $admin_prop->getValue( $agent );
$_GET['tl_req'] = $req;
$_GET['tl_sig'] = $sig;
ob_start();
$page->render();
$html = ob_get_clean();
unset( $_GET['tl_req'], $_GET['tl_sig'] );
sdk_agent_check( 'consent screen lists every requested operation', false !== strpos( $html, 'Read the site environment' ) && false !== strpos( $html, 'Read Acme settings' ) && false !== strpos( $html, 'Read recent PHP errors' ) );
sdk_agent_check( 'consent screen: sensitive operation unchecked, with its warning', (bool) preg_match( '/value="tl-php-errors"\s*\/>/', $html ) && (bool) preg_match( '/value="tl-environment" checked="checked"/', $html ) && false !== strpos( $html, 'cleaning cannot be perfect' ) );
sdk_agent_check( 'consent screen shows reason, reference, length and inactivity choosers', false !== strpos( $html, 'settings page is blank' ) && false !== strpos( $html, 'SDK-AGENT-LINK' ) && false !== strpos( $html, 'name="duration"' ) && false !== strpos( $html, 'name="inactivity"' ) );
$loop = $page->loopback_ok();
sdk_agent_check( 'loopback self-test reaches the route', $loop );
echo '      (loopback warning shown: ' . ( false !== strpos( $html, 'could not reach its own agent address' ) ? 'yes' : 'no' ) . ")\n";

// --- grant.
$GLOBALS['sdk_key_fetches'] = 0;
$link = Link::verify( $agent, $req, $sig, $agent->keys()->fetch(), time() );
$row  = $agent->grant( $link, array( 'tl-environment', 'get-settings', 'not-requested' ), DAY_IN_SECONDS, 1800 );
sdk_agent_check( 'grant minted', is_array( $row ) && 'active' === $row['status'], is_wp_error( $row ) ? $row->get_error_message() : '' );
$map = json_decode( $row['operations'], true );
sdk_agent_check( 'grant holds only ticked, requested operations with their hashes', array( 'tl-environment', 'get-settings' ) === array_keys( $map ) && $map['get-settings'] === $agent->registry()->get( 'get-settings' )['hash'] );
sdk_agent_check( 'grant pins the active key', $row['key_id'] === $kp['id'] && $row['key_pub'] === $kp['pub_hex'] );
sdk_agent_check( 'grant has two slots and a grant event', 2 === sdk_agent_count( 'slots', $row['id'] ) && array( 'grant(granted)' ) === sdk_agent_kinds( $row['id'] ) );
sdk_agent_check( 'grant audience is the normalized home URL', 'https://tl-customer.test' === $row['audience'] );

$sealed = end( $capture->sent );
$opened = sodium_crypto_box_seal_open( $sealed[1], $box );
$doc    = json_decode( (string) $opened, true );
sdk_agent_check( 'delivered payload opens with the vendor box key', is_array( $doc ) && 'acme-support' === $sealed[0] );
sdk_agent_check( 'delivered payload is canonical JSON', $opened === Codec::canonical_json( json_decode( $opened ) ) );
sdk_agent_check( 'delivered payload fields match the contract', array( 'audience', 'blog_id', 'expires_at', 'grant_id', 'inactivity_seconds', 'key_id', 'ns', 'operations', 'request_id', 'run_ref', 'v' ) === array_keys( $doc ) && $doc['grant_id'] === $row['id'] && $doc['run_ref'] === $payload['run_ref'] && 1 === $doc['blog_id'] );
sdk_agent_check( 'delivered operations carry description, hash, input_schema, label, sensitive', array( 'description', 'hash', 'input_schema', 'label', 'sensitive' ) === array_keys( $doc['operations']['tl-environment'] ) && false !== strpos( $opened, '"input_schema":{}' ) );
echo '      payload: ' . substr( $opened, 0, 300 ) . "...\n";

$again = Link::verify( $agent, $req, $sig, $agent->keys()->fetch(), time() );
sdk_agent_check( 'link refused once its request id is used', is_wp_error( $again ) && 'request_used' === $again->get_error_code() );
$dup = $agent->grant( $link, array( 'tl-environment' ), DAY_IN_SECONDS, 1800 );
sdk_agent_check( 'second grant for the same request id refused', is_wp_error( $dup ) );

$capture->fail = true;
list( $r3, $s3 ) = sdk_link( $kp );
$l3 = Link::verify( $agent, $r3, $s3, $agent->keys()->fetch(), time() );
$f3 = $agent->grant( $l3, array( 'tl-environment' ), DAY_IN_SECONDS, 1800 );
$g3 = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$agent->storage()->table('grants')} WHERE request_id = %s", $l3['request_id'] ), ARRAY_A );
sdk_agent_check( 'delivery failure ends the grant', is_wp_error( $f3 ) && 'ended' === $g3['status'] && 'delivery failed' === $g3['end_reason'] );
$capture->fail = false;
$unavail = ( new UnavailableDelivery() )->deliver( 'acme-support', 'x' );
sdk_agent_check( 'delivery outside local/development answers delivery unavailable', is_wp_error( $unavail ) && 'delivery_unavailable' === $unavail->get_error_code() );

// --- customer controls.
$grants = $agent->grants();
sdk_agent_check( 'customer pause', $grants->pause( $row['id'], 'customer' ) && 'paused' === sdk_agent_grant_row( $row['id'] )['status'] );
sdk_agent_check( 'pause on a paused grant changes nothing', ! $grants->pause( $row['id'], 'customer' ) );
sdk_agent_check( 'customer resume', $grants->resume( $row['id'] ) && 'active' === sdk_agent_grant_row( $row['id'] )['status'] );
$new_expiry = $grants->extend( $row['id'] );
sdk_agent_check( 'extend moves the expiry', false !== $new_expiry && $new_expiry > (int) $row['expires_at'] );
sdk_agent_set( $row['id'], array( 'created_at' => time() - 6 * DAY_IN_SECONDS - 12 * HOUR_IN_SECONDS, 'expires_at' => time() + HOUR_IN_SECONDS ) );
$capped = $grants->extend( $row['id'] );
$cur    = sdk_agent_grant_row( $row['id'] );
sdk_agent_check( 'extend stops at 7 days from creation', (int) $cur['expires_at'] === (int) $cur['created_at'] + 7 * DAY_IN_SECONDS, wp_json_encode( array( $capped, $cur['expires_at'] - $cur['created_at'] ) ) );
sdk_agent_check( 'extend at the 7-day limit changes nothing', false === $grants->extend( $row['id'] ) );
sdk_agent_check( 'customer end', $grants->end( $row['id'], 'customer' ) && 'ended' === sdk_agent_grant_row( $row['id'] )['status'] );
sdk_agent_check( 'ended is terminal: resume, pause and extend refused', ! $grants->resume( $row['id'] ) && ! $grants->pause( $row['id'], 'customer' ) && false === $grants->extend( $row['id'] ) && ! $grants->end( $row['id'], 'again' ) );
$k = sdk_agent_kinds( $row['id'] );
sdk_agent_check( 'every change recorded', in_array( 'pause(customer)', $k, true ) && in_array( 'resume(customer)', $k, true ) && 2 <= count( preg_grep( '/^extend/', $k ) ) && in_array( 'end(customer)', $k, true ), implode( ',', $k ) );
$epoch = (int) sdk_agent_grant_row( $row['id'] )['epoch'];
sdk_agent_check( 'pause, resume and end each raised the epoch', 4 === $epoch, (string) $epoch );

// --- capability mapping and the admin form.
$cap = $agent->grant_capability();
$editor = wp_insert_user( array( 'user_login' => 'sdk-agent-editor-' . wp_rand(), 'user_pass' => wp_generate_password(), 'role' => 'editor' ) );
wp_set_current_user( $editor );
sdk_agent_check( 'editor cannot grant or stop', ! current_user_can( $cap ) && ! $agent->current_user_can_stop() );
wp_set_current_user( 1 );
sdk_agent_check( 'administrator can grant', current_user_can( $cap ) );
add_filter( 'trustedlogin/acme-support/agent/grant_capability', function () {
	return 'do_not_allow';
} );
sdk_agent_check( 'remapped grant capability: administrator cannot grant but can still stop', ! current_user_can( $cap ) && $agent->current_user_can_stop() );

$g5 = sdk_agent_mint( $kp, array( 'tl-environment' ), array( 'reference' => 'SDK-AGENT-FORM' ) );
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = $_REQUEST = array( 'tl_agent_action' => 'end', 'grant_id' => $g5['id'], '_wpnonce' => wp_create_nonce( 'tl_agent_end_' . $g5['id'] ) );
$page->load();
sdk_agent_check( 'End from the screen works for manage_options when the grant capability is remapped', 'ended' === sdk_agent_grant_row( $g5['id'] )['status'] );
$g6 = sdk_agent_mint( $kp, array( 'tl-environment' ), array( 'reference' => 'SDK-AGENT-FORM' ) );
$grants->pause( $g6['id'], 'customer' );
$_POST = $_REQUEST = array( 'tl_agent_action' => 'resume', 'grant_id' => $g6['id'], '_wpnonce' => wp_create_nonce( 'tl_agent_resume_' . $g6['id'] ) );
$page->load();
sdk_agent_check( 'Resume from the screen needs the grant capability', 'paused' === sdk_agent_grant_row( $g6['id'] )['status'] );
remove_all_filters( 'trustedlogin/acme-support/agent/grant_capability' );
$page->load();
sdk_agent_check( 'Resume from the screen works with the grant capability', 'active' === sdk_agent_grant_row( $g6['id'] )['status'] );
$_POST = $_REQUEST = array();
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();
$page->render();
$list_html = ob_get_clean();
sdk_agent_check( 'grants list shows grants with actions and activity', false !== strpos( $list_html, 'SDK-AGENT-FORM' ) && false !== strpos( $list_html, 'name="tl_agent_pause"' ) && false !== strpos( $list_html, '<summary>Activity</summary>' ) );
wp_delete_user( $editor );

// --- uninstall.
sdk_agent_cleanup();
$counts = $agent->uninstall();
$left   = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $agent->storage()->table( 'grants' ) ) ) );
$opts   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $agent->storage()->option( '' ) ) . '%' ) );
sdk_agent_check( 'uninstall drops the agent tables and options', 4 === $counts['tables'] && null === $left && 0 === $opts, wp_json_encode( $counts ) );
sdk_agent_check( 'after uninstall the route is not configured', ! $agent->storage()->ready() );
sdk_agent_check( 'install again restores the tables', '' === $agent->storage()->install( true ) && $agent->storage()->ready() );

// --- the stubbed vendor encryption key does not outlive the run.
$during = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $GLOBALS['sdk_vendor_key_option'] ) );
echo '      (vendor key option during the run: ' . ( null === $during ? 'absent' : $during ) . ")\n";
sdk_restore_vendor_key();
$after = $wpdb->get_row( $wpdb->prepare( "SELECT option_value, autoload FROM {$wpdb->options} WHERE option_name = %s", $GLOBALS['sdk_vendor_key_option'] ), ARRAY_A );
sdk_agent_check( 'vendor encryption key option is absent or exactly as before the run', $after === $GLOBALS['sdk_vendor_key_before'] && ( null === $after || false === strpos( $after['option_value'], $box_pub ) ), wp_json_encode( array( $GLOBALS['sdk_vendor_key_before'], $after ) ) );

sdk_agent_summary();
