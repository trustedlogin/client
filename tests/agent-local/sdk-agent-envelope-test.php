<?php
/**
 * Agent access chosen on the Grant form. The grant handle travels inside the
 * access-key envelope sent to the TrustedLogin service, bound to this site.
 * The box is never ticked for the customer, access lasts at most 72 hours,
 * the form names who may use the access and promises only that the listed
 * actions can run, and no agent table exists until the first grant.
 * Service API calls are answered by the site's tl-local-saas-stub.php.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Agent;
use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Delivery;
use TrustedLogin\Agent\Grants;
use TrustedLogin\Agent\Screen;

global $wpdb;

$agent = sdk_agent();
wp_set_current_user( 1 );
$_SERVER['HTTPS'] = 'on'; // The site is served over HTTPS; wp-cli is not.

$stub = WPMU_PLUGIN_DIR . '/tl-local-saas-stub.php';
sdk_agent_check( 'local service stub is installed', file_exists( $stub ) );
$probe = wp_remote_get( 'https://app.trustedlogin.com/' );
sdk_agent_check( 'a request to app.trustedlogin.com is refused', is_wp_error( $probe ) && 'tl_local_saas_stub' === $probe->get_error_code(), is_wp_error( $probe ) ? $probe->get_error_message() : 'answered' );
if ( ! file_exists( $stub ) || ! is_wp_error( $probe ) ) {
	sdk_agent_summary();
	return;
}

$max_seconds = 72 * HOUR_IN_SECONDS;

$kp = sdk_agent_keypair();
sdk_agent_seed_keys( $kp );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( $kp ) {
	if ( false !== strpos( $url, 'tl-vendor.test' ) && false !== strpos( urldecode( $url ), '/trustedlogin/v1/signature_keys' ) ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'generated_at' => time(), 'keys' => array( array( 'id' => $kp['id'], 'public_key' => $kp['pub_hex'], 'status' => 'active' ) ) ) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
		);
	}
	return $pre;
}, 10, 3 );

$box = sodium_crypto_box_keypair();
add_filter( 'trustedlogin/acme-support/vendor_public_key', function () use ( $box ) {
	return bin2hex( sodium_crypto_box_publickey( $box ) );
} );

class SDK_Envelope_Capture implements Delivery {
	public $sent = array();
	public function deliver( string $ns, string $sealed ) {
		$this->sent[] = $sealed;
		return true;
	}
}
$capture = new SDK_Envelope_Capture();
add_filter( 'trustedlogin/acme-support/agent/delivery', function () use ( $capture ) {
	return $capture;
} );

// Envelopes posted to the service, read before the stub answers.
$GLOBALS['sdk_envelopes'] = array();
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( preg_match( '#^https://app\.trustedlogin\.com/api/v1/sites/?$#', (string) $url ) && 'POST' === strtoupper( (string) ( $args['method'] ?? '' ) ) ) {
		$GLOBALS['sdk_envelopes'][] = json_decode( (string) $args['body'], true );
	}
	return $pre;
}, 1, 3 );

$client  = new \TrustedLogin\Client( $agent->config(), false );
$support = new \TrustedLogin\SupportUser( $agent->config(), new \TrustedLogin\Logging( $agent->config() ) );

foreach ( $support->get_all() as $old ) {
	$client->revoke_access( $support->get_user_identifier( $old ) );
}

/** The Grant button's AJAX request: grant or extend support access. */
function sdk_env_grant( $client, $tl_agent = null ) {
	$_POST = array( '_nonce' => wp_create_nonce( 'tl_nonce-' . get_current_user_id() ) );
	if ( null !== $tl_agent ) {
		$_POST['tl_agent'] = $tl_agent;
	}
	$_REQUEST = $_POST;
	add_filter( 'wp_doing_ajax', '__return_true' );
	$GLOBALS['sdk_envelopes'] = array();
	$result = $client->grant_access();
	remove_filter( 'wp_doing_ajax', '__return_true' );
	$_POST = $_REQUEST = array();
	return $result;
}

/** The agent handle in the last envelope: array, null when absent, false when it does not open. */
function sdk_env_handle( $box ) {
	$env  = end( $GLOBALS['sdk_envelopes'] );
	$meta = is_array( $env ) && isset( $env['metaData'] ) && is_array( $env['metaData'] ) ? $env['metaData'] : array();
	if ( ! isset( $meta['tl_agent'] ) ) {
		return null;
	}
	$sealed = is_string( $meta['tl_agent'] ) ? Codec::b64url_decode( $meta['tl_agent'] ) : null;
	$plain  = null === $sealed ? false : sodium_crypto_box_seal_open( $sealed, $box );
	return false === $plain ? false : json_decode( $plain, true );
}

function sdk_env_tables_exist( $agent ) {
	global $wpdb;
	$found = 0;
	foreach ( array( 'grants', 'admissions', 'slots', 'events' ) as $suffix ) {
		$name   = $agent->storage()->table( $suffix );
		$found += ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) ? 1 : 0;
	}
	return $found;
}

/** An Agent built from the acme-support config with some agent settings changed. */
function sdk_env_agent_with( array $agent_settings ) {
	$prop = new ReflectionProperty( sdk_agent()->config(), 'settings' );
	$prop->setAccessible( true );
	$settings          = $prop->getValue( sdk_agent()->config() );
	$settings['agent'] = array_merge( (array) $settings['agent'], $agent_settings );
	$config            = new \TrustedLogin\Config( $settings );
	$logging           = new \TrustedLogin\Logging( $config );
	return new Agent( $config, $logging, new \TrustedLogin\Remote( $config, $logging ) );
}

function sdk_env_toggle_checked( $html ) {
	return (bool) preg_match( '/<input[^>]*name="tl_agent\[enabled\]"[^>]*checked/', $html );
}

function sdk_env_label( $html ) {
	return preg_match( '#class="tl-agent-option__toggle">(.*?)</label>#s', $html, $m ) ? wp_strip_all_tags( $m[1] ) : '';
}

// --- No agent table until the first grant.
$agent->storage()->uninstall();
sdk_agent_check( 'test start: no agent tables', 0 === sdk_env_tables_exist( $agent ) );
$option_html = $agent->screen()->grant_option_html();
$agent->screen()->top_html( array(), '' );
sdk_agent_check( 'opening the Grant page creates no agent table', 0 === sdk_env_tables_exist( $agent ), sdk_env_tables_exist( $agent ) . ' of 4 exist' );
sdk_agent_check( 'the agent option is offered before any table exists', false !== strpos( $option_html, 'name="tl_agent[enabled]"' ) );
sdk_agent_check( 'before the first grant the loopback self-test still reaches the route', $agent->screen()->loopback_ok() );
sdk_agent_check( 'before the first grant the Grant page shows no unreachable-route warning', false === strpos( $option_html, 'could not reach its own agent address' ) );
sdk_agent_check( 'the loopback self-test creates no agent table', 0 === sdk_env_tables_exist( $agent ) );

// --- Never ticked for the customer.
sdk_agent_check( 'the agent option starts unticked', '' !== $option_html && ! sdk_env_toggle_checked( $option_html ) );
$preticked = sdk_env_agent_with( array( 'default_on' => true ) )->screen()->grant_option_html();
sdk_agent_check( 'the agent option starts unticked even when the vendor config sets agent/default_on', '' !== $preticked && ! sdk_env_toggle_checked( $preticked ) );

// --- The form names who may use the access.
$label_any   = sdk_env_label( $option_html );
$label_staff = sdk_env_label( sdk_env_agent_with( array( 'actors' => 'staff' ) )->screen()->grant_option_html() );
$label_bot   = sdk_env_label( sdk_env_agent_with( array( 'actors' => 'bot' ) )->screen()->grant_option_html() );
echo '      labels: [' . $label_any . '] [' . $label_staff . '] [' . $label_bot . "]\n";
sdk_agent_check( 'staff only: the tick box names the support team and no automated agent', false !== stripos( $label_staff, 'support team' ) && false === stripos( $label_staff, 'automated' ) );
sdk_agent_check( 'bot only: the tick box names the automated agent and not the support team', false !== stripos( $label_bot, 'automated' ) && false === stripos( $label_bot, 'support team' ) );
sdk_agent_check( 'both (default): the tick box names the support team and the automated agent', false !== stripos( $label_any, 'support team' ) && false !== stripos( $label_any, 'automated' ) );

// --- Only the listed actions, no read-only promise.
sdk_agent_check( 'the Grant form promises no read-only access', false === stripos( $option_html, 'read-only' ) && false === stripos( $option_html, 'read only' ) );
sdk_agent_check( 'the Grant form promises only the allowed actions, for at most 72 hours', false !== stripos( $option_html, 'only run the actions' ) && false !== strpos( $option_html, '72 hours' ) );
sdk_agent_check( 'no inactivity choice is longer than 72 hours', max( Screen::INACTIVITY ) <= $max_seconds && false === strpos( $option_html, 'value="604800"' ) && Grants::MAX_INACTIVITY <= $max_seconds );

// --- Grant with the box ticked: the handle travels in the envelope.
$created = sdk_env_grant(
	$client,
	array(
		'enabled'    => '1',
		'operations' => array( 'tl-environment', 'tl-plugins' ),
		'inactivity' => '3600',
	)
);
sdk_agent_check( 'support access granted with the agent box ticked', is_array( $created ), is_wp_error( $created ) ? $created->get_error_code() . ' ' . $created->get_error_message() : '' );
sdk_agent_check( 'the first agent grant creates the agent tables', 4 === sdk_env_tables_exist( $agent ) && $agent->storage()->ready() );

$user   = $support->get_first();
$sid    = $user ? $support->get_user_identifier( $user ) : '';
$handle = sdk_env_handle( $box );
$keys   = is_array( $handle ) ? array_keys( $handle ) : array();
sort( $keys );
sdk_agent_check( 'the envelope sent to the service carries the agent handle in metaData.tl_agent, sealed to the vendor', is_array( $handle ), var_export( $handle, true ) );
sdk_agent_check( 'handle fields: no access key hash, no request id, names its site', array( 'actor_policy', 'audience', 'blog_id', 'expires_at', 'grant_id', 'inactivity_seconds', 'key_id', 'ns', 'operations', 'site_url', 'v' ) === $keys, implode( ',', $keys ) );

$row = is_array( $handle ) && isset( $handle['grant_id'] ) ? sdk_agent_grant_row( (string) $handle['grant_id'] ) : null;
sdk_agent_check( 'handle names a live grant that lives with the new support login', is_array( $row ) && 'active' === $row['status'] && $sid === $row['support_id'] );
if ( is_array( $row ) && is_array( $handle ) ) {
	$ops = json_decode( (string) $row['operations'], true );
	sdk_agent_check( 'handle is bound to this site: site_url is the envelope siteUrl, audience is home_url', Codec::normalize_audience( get_site_url() ) === $handle['site_url'] && Codec::site_audience() === $handle['audience'] && end( $GLOBALS['sdk_envelopes'] )['siteUrl'] === get_site_url() );
	sdk_agent_check( 'handle carries namespace, version, key, inactivity and the ticked operations', 'acme-support' === $handle['ns'] && 1 === $handle['v'] && $kp['id'] === $handle['key_id'] && 3600 === $handle['inactivity_seconds'] && array( 'tl-environment', 'tl-plugins' ) === array_keys( $handle['operations'] ) && $ops['tl-plugins'] === $handle['operations']['tl-plugins']['hash'] );
	sdk_agent_check( 'handle allows staff and bot by default', 'any' === $handle['actor_policy'] && 'any' === $row['actor_policy'] );
	sdk_agent_check( 'agent access lasts at most 72 hours although support access lasts a week', (int) $row['expires_at'] <= time() + $max_seconds && (int) $row['expires_at'] === (int) $handle['expires_at'] && (int) $support->get_expiration( $user ) > time() + 6 * DAY_IN_SECONDS, wp_json_encode( array( $row['expires_at'], time() + $max_seconds, $support->get_expiration( $user ) ) ) );
}
sdk_agent_check( 'nothing is sent to the vendor directly at Grant', array() === $capture->sent, count( $capture->sent ) . ' deliveries' );
$last = end( $GLOBALS['sdk_envelopes'] );
$size = isset( $last['metaData']['tl_agent'] ) ? strlen( (string) $last['metaData']['tl_agent'] ) : 0;
echo '      (handle size in metaData: ' . $size . " characters)\n";

// --- Extending support access keeps the handle, and the agent expiry.
$first_id  = is_array( $row ) ? $row['id'] : '';
$first_exp = is_array( $row ) ? (int) $row['expires_at'] : 0;
update_user_option( $user->ID, 'tl_acme-support_expires', time() + 3 * DAY_IN_SECONDS );
$extended = sdk_env_grant( $client );
$again    = sdk_env_handle( $box );
sdk_agent_check( 'extending support access without the box still sends the open grant\'s handle', ! is_wp_error( $extended ) && is_array( $again ) && $first_id === $again['grant_id'] );
sdk_agent_check( 'extending support access does not move the agent expiry', '' !== $first_id && $first_exp === (int) sdk_agent_grant_row( $first_id )['expires_at'] );

// --- Extending with the box ticked replaces the grant.
$renewed = sdk_env_grant(
	$client,
	array(
		'enabled'    => '1',
		'operations' => array( 'tl-environment' ),
		'inactivity' => '3600',
	)
);
$new_handle = sdk_env_handle( $box );
sdk_agent_check( 'ticking the box again starts a new grant and sends its handle', ! is_wp_error( $renewed ) && is_array( $new_handle ) && $first_id !== $new_handle['grant_id'] && 'active' === sdk_agent_grant_row( $new_handle['grant_id'] )['status'] );
sdk_agent_check( 'the replaced grant ends', 'ended' === sdk_agent_grant_row( $first_id )['status'] && 'replaced' === sdk_agent_grant_row( $first_id )['end_reason'] );
$second_id = is_array( $new_handle ) ? $new_handle['grant_id'] : '';

// --- Revoke ends it; a later Grant without the box sends no handle.
$client->revoke_access( $sid );
sdk_agent_check( 'revoking support access ends the agent grant', '' !== $second_id && 'ended' === sdk_agent_grant_row( $second_id )['status'] );
$count_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$agent->storage()->table('grants')}" );
$plain_grant  = sdk_env_grant( $client );
sdk_agent_check( 'Grant without the box: no handle in the envelope and no new grant', ! is_wp_error( $plain_grant ) && null === sdk_env_handle( $box ) && $count_before === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$agent->storage()->table('grants')}" ) );
$client->revoke_access( 'all' );

// --- The service refuses the envelope: support access and agent grant both go.
$refuse = function ( $pre, $args, $url ) {
	if ( preg_match( '#^https://app\.trustedlogin\.com/api/v1/sites/?$#', (string) $url ) ) {
		return array( 'headers' => array(), 'body' => '{"message":"no"}', 'response' => array( 'code' => 500, 'message' => 'Error' ), 'cookies' => array() );
	}
	return $pre;
};
add_filter( 'pre_http_request', $refuse, PHP_INT_MAX, 3 );
$failed = sdk_env_grant( $client, array( 'enabled' => '1', 'operations' => array( 'tl-environment' ), 'inactivity' => '3600' ) );
remove_filter( 'pre_http_request', $refuse, PHP_INT_MAX );
$orphan = sdk_env_handle( $box );
sdk_agent_check( 'when the service refuses, Grant fails, the support login is removed and the agent grant ends', is_wp_error( $failed ) && null === $support->get_first() && is_array( $orphan ) && 'ended' === sdk_agent_grant_row( $orphan['grant_id'] )['status'], is_wp_error( $failed ) ? $failed->get_error_code() : 'granted' );

// --- The vendor's actor setting reaches the handle.
$bot_agent = sdk_env_agent_with( array( 'actors' => 'bot' ) );
$created2  = $client->grant_access();
$_POST     = array(
	'_nonce'   => wp_create_nonce( 'tl_nonce-1' ),
	'tl_agent' => array( 'enabled' => '1', 'operations' => array( 'tl-environment' ), 'inactivity' => '3600' ),
);
$_REQUEST  = $_POST;
add_filter( 'wp_doing_ajax', '__return_true' );
$meta = method_exists( $bot_agent, 'envelope_meta' ) ? $bot_agent->envelope_meta( array() ) : array();
remove_filter( 'wp_doing_ajax', '__return_true' );
$_POST = $_REQUEST = array();
$GLOBALS['sdk_envelopes'] = array( array( 'metaData' => $meta ) );
$bot_handle               = sdk_env_handle( $box );
sdk_agent_check( 'a vendor that allows only its bot gets a bot-only grant', is_array( $bot_handle ) && 'bot' === $bot_handle['actor_policy'] && 'bot' === sdk_agent_grant_row( $bot_handle['grant_id'] )['actor_policy'] );
$client->revoke_access( 'all' );

// --- Request-link grants and Extend are capped too.
$week_support = $client->grant_access();
$link         = array(
	'operations' => array( 'tl-environment' ),
	'request_id' => Codec::random_id(),
	'run_ref'    => Codec::random_id(),
	'reference'  => 'SDK-AGENT-ENVELOPE',
	'actor_type' => 'bot',
	'key_id'     => $kp['id'],
	'key_pub'    => $kp['pub_hex'],
);
$lg = $agent->grant( $link, array( 'tl-environment' ), HOUR_IN_SECONDS );
sdk_agent_check( 'a request-link grant during a week of support access lasts at most 72 hours', is_array( $lg ) && (int) $lg['expires_at'] <= time() + $max_seconds, is_array( $lg ) ? (string) $lg['expires_at'] : $lg->get_error_code() );

$long = sdk_agent_mint( $kp, array( 'tl-environment' ), array( 'reference' => 'SDK-AGENT-ENVELOPE', 'expires_at' => time() + 10 * DAY_IN_SECONDS ) );
sdk_agent_check( 'no grant is stored with more than 72 hours left', is_array( $long ) && (int) $long['expires_at'] <= time() + $max_seconds );
$ext = is_array( $long ) ? $agent->grants()->extend( $long['id'] ) : false;
sdk_agent_check( 'Extend never sets an expiry more than 72 hours away', false === $ext || (int) $ext <= time() + $max_seconds, (string) $ext );
$client->revoke_access( 'all' );

list( $req, $sig ) = ( function () use ( $kp ) {
	$payload = array(
		'actor_type'       => 'staff',
		'audience'         => Codec::site_audience(),
		'duration_minutes' => 60,
		'expires_at'       => time() + 3600,
		'key_id'           => $kp['id'],
		'ns'               => 'acme-support',
		'operations'       => array( 'tl-environment' ),
		'reason'           => 'Checking the environment',
		'reference'        => 'SDK-AGENT-ENVELOPE',
		'request_id'       => Codec::random_id(),
		'run_ref'          => Codec::random_id(),
		'v'                => 1,
		'vendor_website'   => 'https://tl-vendor.test',
	);
	$req = Codec::b64url_encode( Codec::canonical_json( $payload ) );
	return array( $req, Codec::b64url_encode( sodium_crypto_sign_detached( "TL-AGENT-LINK-1\n" . $req, $kp['secret'] ) ) );
} )();
$_GET['tl_req'] = $req;
$_GET['tl_sig'] = $sig;
$panel          = $agent->screen()->request_panel_html();
unset( $_GET['tl_req'], $_GET['tl_sig'] );
sdk_agent_check( 'request panel shown', false !== strpos( $panel, 'id="tl-agent-request"' ), wp_strip_all_tags( $panel ) );
sdk_agent_check( 'request panel promises only the ticked actions, not read-only access', false === stripos( $panel, 'read only' ) && false === stripos( $panel, 'read-only' ) && false !== stripos( $panel, 'only run the actions' ) );

// Cleanup.
$ids = $wpdb->get_col( "SELECT id FROM {$agent->storage()->table('grants')} WHERE reference = '' OR reference = 'SDK-AGENT-ENVELOPE'" );
foreach ( $ids as $id ) {
	foreach ( array( 'events', 'slots', 'admissions' ) as $suffix ) {
		$wpdb->delete( $agent->storage()->table( $suffix ), array( 'grant_id' => $id ) );
	}
	$wpdb->delete( $agent->storage()->table( 'grants' ), array( 'id' => $id ) );
}
echo 'cleaned up ' . ( count( $ids ) + sdk_agent_cleanup() ) . " test grants\n";
sdk_agent_summary();
