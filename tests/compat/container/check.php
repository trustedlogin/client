<?php
/**
 * Runs one check inside an installed WordPress and prints "ok", the value asked for, or what went wrong.
 *
 * Usage: php check.php <WordPress folder> <check>
 *
 * @package TrustedLogin\Client
 */

$check = $argv[2];

if ( 'install' === $check ) {
	define( 'WP_INSTALLING', true );
}

if ( 'uninstall-older-support-user' === $check ) {
	define( 'COMPAT_OLDER_SUPPORT_USER', true );
}

if ( 'revoke-older-cron' === $check || 'extend-older-cron' === $check ) {
	define( 'COMPAT_OLDER_CRON', true );
}

if ( 'scheduled-removal-turned-off' === $check ) {
	define( 'TRUSTEDLOGIN_DISABLE', true );
}

// Holds back the output, so a check that logs in can still send cookies.
ob_start();

require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

/**
 * Prints a value and ends the process.
 *
 * @param string $value Value.
 */
function compat_print( $value ) {
	ob_end_clean();
	echo $value;
	exit;
}

/**
 * Prints "ok", or what went wrong, and ends the process.
 *
 * @param bool   $passed  Whether the check passed.
 * @param string $problem What to print when it didn't.
 */
function compat_result( $passed, $problem = 'failed' ) {
	compat_print( $passed ? 'ok' : $problem );
}

/**
 * Creates the support user, replacing the one an earlier check left.
 *
 * @param string $site_hash Site identifier hash.
 * @param int    $expires   When access ends, as a timestamp.
 *
 * @return int User ID.
 */
function compat_create_support_user( $site_hash, $expires ) {
	$existing = get_user_by( 'login', 'support-agent' );

	if ( $existing ) {
		wp_delete_user( $existing->ID );
	}

	$user_id = wp_insert_user(
		array(
			'user_login'      => 'support-agent',
			'user_pass'       => 'password',
			'user_email'      => 'agent@example.com',
			'role'            => 'editor',
			'user_registered' => gmdate( 'Y-m-d H:i:s', time() - WEEK_IN_SECONDS ),
		)
	);

	update_user_option( $user_id, 'tl_pro-block-builder_id', TrustedLogin\Encryption::hash( $site_hash ), true );
	update_user_option( $user_id, 'tl_pro-block-builder_site_hash', $site_hash, true );
	update_user_option( $user_id, 'tl_pro-block-builder_expires', $expires );

	return $user_id;
}

/**
 * Prints the cookies of a logged-in user and ends the process.
 *
 * @param int $user_id User ID.
 */
function compat_print_login_cookies( $user_id ) {
	$expires = time() + DAY_IN_SECONDS;
	$token   = WP_Session_Tokens::get_instance( $user_id )->create( $expires );
	$cookies = array(
		AUTH_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user_id, $expires, 'auth', $token ) ),
		LOGGED_IN_COOKIE . '=' . rawurlencode( wp_generate_auth_cookie( $user_id, $expires, 'logged_in', $token ) ),
	);
	compat_print( implode( '; ', $cookies ) );
}

if ( 'install' === $check ) {
	require ABSPATH . 'wp-admin/includes/upgrade.php';
	wp_install( 'Compat', 'admin', 'admin@example.com', false, '', 'password' );
	update_option( 'active_plugins', array( 'pro-block-builder/pro-block-builder.php' ) );
	compat_result( true );
}

if ( 'admin-cookie' === $check ) {
	compat_print_login_cookies( 1 );
}

if ( 'support-user-removed' === $check ) {
	compat_result( ! get_user_by( 'login', 'support-agent' ), 'the support user still exists' );
}

$config       = pro_block_builder_config();
$is_supported = TrustedLogin\Client::is_wp_supported();
$site_hash    = str_repeat( 'c3d4', 32 );
$identifier   = TrustedLogin\Encryption::hash( $site_hash );
$tomorrow     = time() + DAY_IN_SECONDS;
$yesterday    = time() - DAY_IN_SECONDS;

switch ( $check ) {
	// The vendor turned agent access on, and this PHP is too old for it.
	case 'no-agent-code':
		$agent_files = preg_grep( '#/src/Agent/#', get_included_files() );
		$client      = new TrustedLogin\Client( $config, false );
		compat_result( 70200 > PHP_VERSION_ID && ! $agent_files && null === $client->agent(), 'agent access loaded: ' . implode( ', ', $agent_files ) );
		break;

	case 'can-grant-access':
		compat_print( $is_supported ? 'yes' : 'no' );
		break;

	case 'create-support-user':
		compat_result( 0 < compat_create_support_user( $site_hash, $tomorrow ) );
		break;

	case 'agent-cookie':
		compat_print_login_cookies( compat_create_support_user( $site_hash, $tomorrow ) );
		break;

	case 'expire-access':
		$user = get_user_by( 'login', 'support-agent' );
		compat_result( update_user_option( $user->ID, 'tl_pro-block-builder_expires', $yesterday ) );
		break;

	// On a supported version, grant_access() passes the version check and stops at the next one: this site has no HTTPS.
	case 'grant':
		wp_set_current_user( 1 );
		$client   = new TrustedLogin\Client( $config, false );
		$result   = $client->grant_access();
		$code     = is_wp_error( $result ) ? $result->get_error_code() : 'granted';
		$expected = $is_supported ? 'fails_ssl_requirement' : 'unsupported_wordpress';
		compat_result( $expected === $code, "expected $expected, got $code" );
		break;

	case 'extend':
		$user_id = compat_create_support_user( $site_hash, $tomorrow );
		wp_set_current_user( 1 );
		$client       = new TrustedLogin\Client( $config, false );
		$result       = $client->grant_access();
		$was_refused  = is_wp_error( $result ) && 'unsupported_wordpress' === $result->get_error_code();
		$was_extended = $tomorrow < (int) get_user_option( 'tl_pro-block-builder_expires', $user_id );
		compat_result( $is_supported ? ! $was_refused : ( $was_refused && ! $was_extended ), $was_refused ? 'extending was refused' : 'extending was not refused' );
		break;

	case 'login':
		$user_id      = compat_create_support_user( $site_hash, $tomorrow );
		$support_user = new TrustedLogin\SupportUser( $config, new TrustedLogin\Logging( $config ) );
		$support_user->maybe_login( $identifier );
		compat_result( get_current_user_id() === $user_id, 'the agent is not logged in' );
		break;

	// PHP's own parse_url() can't read some of the URLs that start with a slash.
	case 'parse-url':
		$urls = array(
			'/wp-login.php?x=a:80'          => array( 'path' => '/wp-login.php', 'query' => 'x=a:80' ),
			'/page:1'                       => array( 'path' => '/page:1' ),
			'/login?to=https://example.com' => array( 'path' => '/login', 'query' => 'to=https://example.com' ),
			'//example.com/a'               => array( 'host' => 'example.com', 'path' => '/a' ),
			'https://example.com:8080/a?b'  => array( 'scheme' => 'https', 'host' => 'example.com', 'port' => 8080, 'path' => '/a', 'query' => 'b' ),
		);

		foreach ( $urls as $url => $expected ) {
			$parts = TrustedLogin\Utils::parse_url( $url );

			if ( $expected !== $parts ) {
				compat_result( false, $url . ' gave ' . json_encode( $parts ) );
			}
		}

		compat_result( true );
		break;

	case 'scheduled-removal':
	case 'scheduled-removal-turned-off':
		$user_id = compat_create_support_user( $site_hash, $yesterday );
		do_action( 'trustedlogin/pro-block-builder/access/revoke', $identifier );
		compat_result( ! get_user_by( 'id', $user_id ), 'the support user still exists' );
		break;

	// One plugin sorts every user query by last login. Another runs a user query of its own during each one.
	case 'scheduled-removal-changed-queries':
		$user_id = compat_create_support_user( $site_hash, $yesterday );
		update_user_meta( 1, 'last_login', time() );

		add_action(
			'pre_get_users',
			function ( $query ) {
				$query->set( 'meta_key', 'last_login' );
				$query->set( 'orderby', 'meta_value_num' );
			}
		);

		$is_nested = false;
		add_action(
			'pre_get_users',
			function () use ( &$is_nested ) {
				if ( ! $is_nested ) {
					$is_nested = true;
					get_users( array( 'number' => 1 ) );
					$is_nested = false;
				}
			},
			20
		);

		do_action( 'trustedlogin/pro-block-builder/access/revoke', $identifier );
		compat_result( ! get_user_by( 'id', $user_id ) && get_user_by( 'id', 1 ), 'the support user still exists, or the admin does not' );
		break;

	case 'expired-access-cleanup':
		$user_id = compat_create_support_user( $site_hash, $yesterday );
		do_action( TrustedLogin\Cron::RECONCILE_HOOK );
		compat_result( ! get_user_by( 'id', $user_id ), 'the support user still exists' );
		break;

	// The log folder's parent is a file, so it can't be created.
	case 'log-folder-missing':
		$settings                         = $config->get_settings();
		$settings['logging']['directory'] = ABSPATH . 'index.php/logs/';
		$logging                          = new TrustedLogin\Logging( new TrustedLogin\Config( $settings ) );
		$logging->log( 'Not written.', __METHOD__, 'error' );
		compat_result( true );
		break;

	case 'uninstall':
		$user_id = compat_create_support_user( $site_hash, $tomorrow );
		$logging = new TrustedLogin\Logging( $config );
		$logging->log( 'Creates the log file.', __METHOD__, 'error' );
		$report     = TrustedLogin\Client::uninstall( $config );
		$is_removed = ! get_user_by( 'id', $user_id ) && 0 < $report['log_files'];
		compat_result( $is_removed, 'the support user or the log file still exists: ' . wp_json_encode( $report ) );
		break;

	case 'lookup-queries':
		$user_ids = array();

		for ( $i = 1; $i <= 5; $i++ ) {
			$user_ids[] = wp_create_user( "agent-$i", 'password', "agent-$i@example.com" );
			update_user_option( end( $user_ids ), 'tl_pro-block-builder_id', md5( $i ), true );
		}

		$support_user = new TrustedLogin\SupportUser( $config, new TrustedLogin\Logging( $config ) );
		wp_cache_flush();
		$before  = $wpdb->num_queries;
		$found   = $support_user->get_ids();
		$queries = $wpdb->num_queries - $before;
		array_map( 'wp_delete_user', $user_ids );
		compat_result( ! array_diff( $user_ids, $found ) && 3 >= $queries, count( $found ) . " users in $queries queries" );
		break;

	case 'extend-older-cron':
		$user_id = compat_create_support_user( $site_hash, $tomorrow );
		$user    = new TrustedLogin\SupportUser( $config, new TrustedLogin\Logging( $config ) );
		$hook    = 'trustedlogin/pro-block-builder/access/revoke';
		$args    = array( $identifier, 'expiry' );
		$expires = $tomorrow + DAY_IN_SECONDS;
		$older   = ! method_exists( 'TrustedLogin\\Cron', 'queue_saas_revoke' );
		$first   = $user->extend( $user_id, $site_hash, $expires );
		$created = true === $first && $expires === wp_next_scheduled( $hook, $args );
		wp_schedule_single_event( $tomorrow, $hook, array( $identifier ) );
		$second = $user->extend( $user_id, $site_hash, $expires + HOUR_IN_SECONDS );
		$moved  = true === $second && $expires + HOUR_IN_SECONDS === wp_next_scheduled( $hook, $args );
		$legacy = wp_next_scheduled( $hook, array( $identifier ) );
		wp_clear_scheduled_hook( $hook, $args );
		wp_delete_user( $user_id );
		compat_result( $older && $created && $moved && ! $legacy, 'expiry timer was not restored or replaced' );
		break;

	case 'revoke-older-cron':
		$user_id = compat_create_support_user( $site_hash, $tomorrow );
		$client  = new TrustedLogin\Client( $config, false );
		$older   = ! method_exists( 'TrustedLogin\\Cron', 'queue_saas_revoke' );
		$revoked = $client->revoke_access( $identifier );
		$queue   = get_option( 'tl_pro-block-builder_pending_saas_revoke', array() );
		$kept    = 1 === count( $queue ) && ! $client->retry_saas_revoke( key( $queue ) );
		compat_result( $older && true === $revoked && ! get_userdata( $user_id ) && $kept, 'the revoke did not leave a retry for HTTPS' );
		break;

	// Every user query matches every user, as a user search plugin can make it do.
	case 'uninstall-older-support-user':
		$user_id   = compat_create_support_user( $site_hash, $tomorrow );
		$member_id = username_exists( 'member' );
		$member_id = $member_id ? $member_id : wp_create_user( 'member', 'password', 'member@example.com' );

		add_action(
			'pre_user_query',
			function ( $query ) {
				global $wpdb;

				$query->query_from  = "FROM $wpdb->users";
				$query->query_where = 'WHERE 1=1';
			}
		);

		$endpoint  = new TrustedLogin\Endpoint( $config, new TrustedLogin\Logging( $config ) );
		$secret_id = $endpoint->generate_secret_id( $site_hash );
		$is_older  = ! method_exists( 'TrustedLogin\\SupportUser', 'get_ids' );
		$report    = TrustedLogin\Client::uninstall( $config );

		$is_removed   = ! get_user_by( 'id', $user_id );
		$members_stay = get_user_by( 'id', 1 ) && get_user_by( 'id', $member_id );

		// This site has no HTTPS, so the report lists the secret ID instead of sending it.
		$is_secret_id_right = array( $secret_id ) === $report['saas_revokes_failed'];
		compat_result( $is_older && $is_removed && $members_stay && $is_secret_id_right, 'removed: ' . wp_json_encode( $is_removed ) . ', members stay: ' . wp_json_encode( $members_stay ) . ', right secret ID: ' . wp_json_encode( $is_secret_id_right ) );
		break;

	default:
		compat_result( false, 'unknown check' );
}
