<?php
/**
 * Prepares the browser check: test key list, and a signed request link in
 * the old agent page form. Prints JSON.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Codec;

$agent = sdk_agent();
$agent->storage()->install( true );
sdk_agent_cleanup();
delete_option( 'sdk_agent_test_saas_calls' );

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
	),
	JSON_UNESCAPED_SLASHES
);
