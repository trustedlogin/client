<?php
/**
 * Prepares the browser check: no support login, no agent grants, the test
 * key list, and a signed request link in the old page form for the
 * fallback step. Prints JSON.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Codec;

global $wpdb;
$agent = sdk_agent();
sdk_agent_cleanup();
$agent->uninstall();
$agent->storage()->install( true );
delete_option( 'tl_local_saas_stub_calls' );

$_SERVER['HTTPS'] = 'on';
wp_set_current_user( 1 );
( new \TrustedLogin\Client( $agent->config(), false ) )->revoke_access( 'all' );

$kp = sdk_agent_keypair();
sdk_agent_seed_keys( $kp );

$payload = array(
	'actor_type'       => 'bot',
	'audience'         => Codec::site_audience(),
	'duration_minutes' => 60,
	'expires_at'       => time() + 3600,
	'key_id'           => $kp['id'],
	'ns'               => 'acme-support',
	'operations'       => array( 'tl-environment', 'tl-plugins', 'tl-php-errors', 'get-settings' ),
	'reason'           => 'Customer reports the settings page is blank',
	'reference'        => 'SDK-AGENT-BROWSER',
	'request_id'       => Codec::random_id(),
	'run_ref'          => Codec::random_id(),
	'v'                => 1,
	'vendor_website'   => 'https://tl-vendor.test',
);
$req = Codec::b64url_encode( Codec::canonical_json( $payload ) );
$sig = Codec::b64url_encode( sodium_crypto_sign_detached( "TL-AGENT-LINK-1\n" . $req, $kp['secret'] ) );

echo wp_json_encode(
	array(
		'legacy_url' => admin_url( 'admin.php?page=trustedlogin-agent-acme-support&tl_req=' . $req . '&tl_sig=' . $sig ),
		'request_id' => $payload['request_id'],
		'since'      => time(),
	),
	JSON_UNESCAPED_SLASHES
);
