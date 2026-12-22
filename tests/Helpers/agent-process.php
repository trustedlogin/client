<?php
/**
 * A PHP process of its own that a test starts, on the test's database.
 *
 * Usage: php agent-process.php <call|calls|sql|load|disabled|agents-off|uninstall|errors>
 *
 * Prints READY once WordPress runs, waits for a line of JSON, and prints RESULT with its answer as JSON.
 *
 * - call: sends the signed call it gets. Lets a test send calls at the same time.
 * - calls: sends the signed calls it gets, one after the other. Answers with the code of each refusal and the
 *   database errors.
 * - sql: sends one statement (`sql`) to the database. Answers with the rows it changed (`changed`) and the error.
 * - disabled: turns TrustedLogin off with its constant, then deletes a user (`delete`) or runs the hourly job (`hourly`).
 * - agents-off: does the same with the vendor's plugin after it turned agent access off.
 * - uninstall: deletes a plugin (`plugin`) as WordPress does, with the SDK of a plugin folder (`runs_from`). Answers
 *   with the report of Client::uninstall().
 * - errors: writes the lines it gets to the site's debug.log and answers with what tl-php-errors makes of them.
 *   `{NAME}` in a line becomes the value of that constant.
 * - load: starts the vendor's plugin with the settings it gets. Answers with the files of src/Agent that PHP loaded,
 *   what the REST API answers to a visitor, and what the site adds to its public pages.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentSite;

// The test's own process has installed WordPress.
putenv( 'WP_TESTS_SKIP_INSTALL=1' );

// A real site has its own salts. The test settings only have a placeholder, and PHP warns that this one stays.
define( 'AUTH_KEY', bin2hex( random_bytes( 32 ) ) );

if ( 'errors' === $argv[1] ) {
	define( 'WP_DEBUG_LOG', sys_get_temp_dir() . '/tl-agent-' . bin2hex( random_bytes( 8 ) ) . '.log' );
	define( 'ACME_LICENSE_KEY', 'acme-4f7a-91b2-hunter' );
	define( 'ACME_CACHE_KEY', 'woocommerce' );
}

require dirname( __DIR__ ) . '/bootstrap.php';
require __DIR__ . '/AgentSite.php';

if ( 'disabled' === $argv[1] ) {
	define( 'TRUSTEDLOGIN_DISABLE', true );

	try {
		AgentSite::start();
	} catch ( Exception $exception ) {
		echo $exception->getMessage() . "\n";
	}
} elseif ( 'agents-off' === $argv[1] ) {
	AgentSite::start( array( 'enabled' => false ) );
} elseif ( ! in_array( $argv[1], array( 'load', 'uninstall', 'errors', 'sql' ), true ) ) {
	AgentSite::start();
}

echo "READY\n";

$given = json_decode( (string) fgets( STDIN ), true );

if ( 'call' === $argv[1] ) {
	$answer = AgentSite::call( $given );
} elseif ( 'calls' === $argv[1] ) {
	add_filter(
		'trustedlogin/' . AgentSite::NS . '/agent/calls_per_minute',
		static function () {
			return 999;
		}
	);

	$answer = array( 'refused' => array() );

	foreach ( $given as $signed ) {
		list( , $body ) = AgentSite::call( $signed );

		if ( ! $body['ok'] ) {
			$answer['refused'][] = $body['code'];
		}
	}

	$answer['errors'] = wp_list_pluck( (array) $GLOBALS['EZSQL_ERROR'], 'error_str' );
} elseif ( 'sql' === $argv[1] ) {
	$answer = array(
		'changed' => $GLOBALS['wpdb']->query( $given['sql'] ),
		'error'   => $GLOBALS['wpdb']->last_error,
	);
} elseif ( in_array( $argv[1], array( 'disabled', 'agents-off' ), true ) ) {
	if ( ! empty( $given['delete'] ) ) {
		require_once ABSPATH . 'wp-admin/includes/user.php';
		wp_delete_user( $given['delete'] );
	}

	if ( ! empty( $given['hourly'] ) ) {
		do_action( TrustedLogin\Cron::RECONCILE_HOOK );
	}

	$answer = isset( rest_get_server()->get_routes()[ AgentSite::ROUTE ] ) ? 'Agent access is not turned off.' : 'ok';
} elseif ( 'errors' === $argv[1] ) {
	$constants = array();

	foreach ( get_defined_constants( true )['user'] as $name => $value ) {
		if ( is_string( $value ) ) {
			$constants[ '{' . $name . '}' ] = $value;
		}
	}

	// WordPress only does this when WP_DEBUG is on, and the test settings decide about that.
	ini_set( 'error_log', WP_DEBUG_LOG );
	file_put_contents( WP_DEBUG_LOG, strtr( implode( "\n", $given ), $constants ) . "\n" );
	$answer = TrustedLogin\Agent\ErrorLog::from_environment()->read( array(), time() );
	unlink( WP_DEBUG_LOG );

	// The test compares the answer with these.
	$answer['constants'] = $constants;
} elseif ( 'uninstall' === $argv[1] ) {
	define( 'WP_UNINSTALL_PLUGIN', $given['plugin'] );
	wp_register_plugin_realpath( WP_PLUGIN_DIR . '/' . $given['runs_from'] . '/client.php' );

	$answer = TrustedLogin\Client::uninstall( AgentSite::NS );
} else {
	if ( isset( $given['wp_version'] ) ) {
		$version = new ReflectionProperty( TrustedLogin\Utils::class, 'wp_version' );
		$version->setAccessible( true );
		$version->setValue( null, $given['wp_version'] );
	}

	// As plugins that hide the version of WordPress do.
	if ( isset( $given['shown_version'] ) ) {
		$GLOBALS['wp_version'] = $given['shown_version'];
	}

	$client = new TrustedLogin\Client( AgentSite::config( $given['agent'] ) );
	do_action( 'admin_menu' );
	do_action( 'admin_init' );
	rest_get_server();

	$folder = dirname( __DIR__, 2 ) . '/src/Agent/';
	$answer = array(
		'files' => array(),
		'rest'  => array(),
	);

	foreach ( get_included_files() as $file ) {
		if ( 0 === strpos( $file, $folder ) ) {
			$answer['files'][] = substr( $file, strlen( $folder ) );
		}
	}

	foreach ( array( 'GET /', 'GET /wp/v2/posts', 'POST /wp/v2/posts', 'GET /wp/v2/users/me', 'POST ' . AgentSite::ROUTE ) as $line ) {
		list( $method, $route ) = explode( ' ', $line );

		$response = rest_do_request( new WP_REST_Request( $method, $route ) );

		$answer['rest'][ $line ] = array( $response->get_status(), $response->get_data() );
	}

	ob_start();
	wp_head();
	wp_footer();
	$answer['page'] = ob_get_clean();
}

echo 'RESULT ' . wp_json_encode( $answer ) . "\n";
