<?php
/**
 * Built-in operation checks (tl-environment, tl-plugins, tl-php-errors).
 * Operations run in-process through the same guarded path the route uses.
 */
require __DIR__ . '/sdk-agent-lib.php';

use TrustedLogin\Agent\Builtins;
use TrustedLogin\Agent\ErrorLog;
use TrustedLogin\Agent\Grant;
use TrustedLogin\Agent\Registry;

global $wpdb;

$agent = sdk_agent();
$agent->storage()->install();
$grant = new Grant( array( 'id' => str_repeat( 'a', 32 ), 'blog_id' => 1, 'reference' => 'x', 'operations' => '{}', 'expires_at' => time() + 60 ) );

function sdk_run( $name, $input = array() ) {
	$agent = sdk_agent();
	$op    = $agent->registry()->get( $name );
	$in    = Registry::prepare_input( $op, $input );
	return $agent->run_operation( $op, new Grant( array( 'id' => str_repeat( 'a', 32 ), 'blog_id' => 1, 'reference' => 'x', 'operations' => '{}', 'expires_at' => time() + 60 ) ), $in );
}

function sdk_no_paths( $json ) {
	$abs = rtrim( ABSPATH, '/' );
	return false === strpos( $json, $abs ) && ! preg_match( '#(?<![\w.:/\]])/(var|srv|home|usr|tmp|etc|opt|root)/#', $json );
}

// --- tl-environment.
$env = sdk_run( 'tl-environment' );
sdk_agent_check( 'tl-environment answers', $env['ok'] && isset( $env['value']->php_version ), wp_json_encode( $env ) );
sdk_agent_check( 'tl-environment: no ABSPATH or absolute path', sdk_no_paths( $env['json'] ) );
foreach ( array( DB_PASSWORD, DB_USER, DB_NAME, DB_HOST ) as $secret ) {
	if ( strlen( $secret ) > 3 && false !== strpos( $env['json'], $secret ) ) {
		sdk_agent_check( 'tl-environment: no database credentials', false, 'found a credential' );
	}
}
sdk_agent_check( 'tl-environment: database reduced to type and x.y.z', in_array( $env['value']->database->type, array( 'mysql', 'mariadb' ), true ) && preg_match( '/^\d+\.\d+\.\d+$/', $env['value']->database->version ), wp_json_encode( $env['value']->database ) );
sdk_agent_check( 'tl-environment: WP_DEBUG_LOG is a boolean', is_bool( $env['value']->debug->wp_debug_log ) );

add_filter( 'debug_information', function ( $info ) {
	$info['wp-core']['fields']['sdk_extra'] = array( 'label' => 'x', 'value' => 'LEAK' );
	return $info;
} );
$env2 = sdk_run( 'tl-environment' );
sdk_agent_check( 'tl-environment: a debug_information filter changes nothing', $env['json'] === $env2['json'] );

// --- outbound HTTP refused during a built-in, which still answers.
$GLOBALS['sdk_http_seen'] = null;
add_filter( 'pre_option_permalink_structure', function ( $pre ) {
	$GLOBALS['sdk_http_seen'] = wp_remote_get( 'https://tl-vendor.test/' );
	return $pre;
} );
$env3 = sdk_run( 'tl-environment' );
sdk_agent_check( 'wp_remote_get during a built-in is refused and the built-in answers', $env3['ok'] && is_wp_error( $GLOBALS['sdk_http_seen'] ) && 'trustedlogin_agent_no_http' === $GLOBALS['sdk_http_seen']->get_error_code(), is_wp_error( $GLOBALS['sdk_http_seen'] ) ? $GLOBALS['sdk_http_seen']->get_error_code() : 'not an error' );
remove_all_filters( 'pre_option_permalink_structure' );
$after_http = wp_remote_get( 'https://tl-vendor.test/', array( 'sslverify' => false ) );
sdk_agent_check( 'outbound HTTP works again after the operation', ! is_wp_error( $after_http ) || 'trustedlogin_agent_no_http' !== $after_http->get_error_code() );

// --- tl-plugins.
$plugins = sdk_run( 'tl-plugins' );
sdk_agent_check( 'tl-plugins answers', $plugins['ok'] && is_array( $plugins['value']->plugins ) && count( $plugins['value']->plugins ) > 0, wp_json_encode( $plugins ) );
$first = array_keys( (array) $plugins['value']->plugins[0] );
sort( $first );
sdk_agent_check( 'tl-plugins: only the listed plugin fields', array( 'active', 'auto_update', 'file', 'name', 'network_active', 'update_available', 'update_version', 'version' ) === $first, implode( ',', $first ) );
sdk_agent_check( 'tl-plugins: no ABSPATH or absolute path', sdk_no_paths( $plugins['json'] ) );
add_filter( 'extra_plugin_headers', function ( $h ) {
	$h[] = 'Author';
	$h[] = 'SDK Extra';
	return $h;
} );
wp_cache_delete( 'plugins', 'plugins' );
$plugins2 = sdk_run( 'tl-plugins' );
sdk_agent_check( 'tl-plugins: an extra_plugin_headers filter changes nothing', $plugins['json'] === $plugins2['json'] );
sdk_agent_check( 'tl-plugins: acme-support listed as active', false !== strpos( $plugins['json'], '"file":"acme-support/acme-support.php"' ) && false !== strpos( $plugins['json'], '"active":true' ) );

// --- builtin_operations filter can remove, never add.
add_filter( 'trustedlogin/acme-support/agent/builtin_operations', function () {
	return array( 'tl-environment', 'sdk-not-builtin', 'tl-evil' );
} );
$reg = new Registry( 'acme-support', new Builtins() );
remove_all_actions( 'trustedlogin/acme-support/agent/register_operations' );
$names = array_keys( $reg->all() );
sdk_agent_check( 'builtin_operations filter: unknown names add nothing, removed ones are gone', array( 'tl-environment' ) === $names, implode( ',', $names ) );
remove_all_filters( 'trustedlogin/acme-support/agent/builtin_operations' );

// --- registration rules.
$reg2 = new Registry( 'acme-support', new Builtins() );
$reg2->load();
$base = array(
	'label'         => 'x',
	'input_schema'  => array(),
	'output_schema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array( 'a' => array( 'type' => 'string' ) ) ),
	'permission'    => '__return_true',
	'execute'       => '__return_empty_array',
);
$errors = array(
	'reserved tl- name'     => $reg2->register( 'tl-mine', $base ),
	'reserved end'          => $reg2->register( 'end', $base ),
	'bad name'              => $reg2->register( 'Bad_Name', $base ),
	'deadline over 15'      => $reg2->register( 'slow-op', array_merge( $base, array( 'deadline_seconds' => 16 ) ) ),
	'credential field'      => $reg2->register( 'leaky', array_merge( $base, array( 'output_schema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array( 'api_key' => array( 'type' => 'string' ) ) ) ) ) ),
	'open object'           => $reg2->register( 'open', array_merge( $base, array( 'output_schema' => array( 'type' => 'object', 'properties' => array() ) ) ) ),
);
$ok_marked = $reg2->register( 'marked', array_merge( $base, array( 'output_schema' => array( 'type' => 'object', 'additionalProperties' => false, 'properties' => array( 'token_count' => array( 'type' => 'integer', 'x-tl-not-secret' => true, 'x-tl-not-secret-reason' => 'A number of tokens used, not a token.' ) ) ) ) ) );
$dup = $reg2->register( 'marked', $base );
foreach ( $errors as $label => $result ) {
	sdk_agent_check( "registration refused: {$label}", is_wp_error( $result ) );
}
sdk_agent_check( 'registration accepted: credential-like name marked not secret with a reason', true === $ok_marked );
sdk_agent_check( 'registration refused: duplicate name', is_wp_error( $dup ) );
$h1 = Registry::hash( 'a', array(), $base['output_schema'] );
$h2 = Registry::hash( 'a', array(), array( 'properties' => $base['output_schema']['properties'], 'additionalProperties' => false, 'type' => 'object' ) );
sdk_agent_check( 'hash ignores key order and labels', $h1 === $h2 && 64 === strlen( $h1 ) );

// --- output pruning and size cap.
$prune_op = array( 'output_schema' => $base['output_schema'], 'max_output_bytes' => 100 );
$pruned   = Registry::prepare_output( $prune_op, array( 'a' => 'kept', 'b' => 'dropped' ) );
sdk_agent_check( 'output: undeclared fields are refused by the schema', is_wp_error( $pruned ) );
$big = Registry::prepare_output( $prune_op, array( 'a' => str_repeat( 'x', 200 ) ) );
sdk_agent_check( 'output: size cap enforced', is_wp_error( $big ) && 'output_too_large' === $big->get_error_code() );

// --- salts: reading secrets writes no salt options.
$salt_rows = function () use ( $wpdb ) {
	return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name REGEXP '^(auth|secure_auth|logged_in|nonce)_(key|salt)$' ORDER BY option_name" );
};
$before = $salt_rows();
ErrorLog::collect_secrets();
sdk_run( 'tl-php-errors' );
sdk_agent_check( 'no salt options written by tl-php-errors', $before === $salt_rows(), wp_json_encode( array( $before, $salt_rows() ) ) );
$src = '';
foreach ( glob( dirname( __DIR__, 2 ) . '/src/Agent/*.php' ) as $file ) {
	foreach ( token_get_all( file_get_contents( $file ) ) as $tok ) {
		if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
			continue;
		}
		$src .= is_array( $tok ) ? $tok[1] : $tok;
	}
}
sdk_agent_check( 'agent code never calls wp_salt()', false === strpos( $src, 'wp_salt(' ) );

// --- tl-php-errors file choice.
$dir = '/tmp/sdk-agent-logs-' . getmypid();
@mkdir( $dir );
$now  = time();
$ts   = gmdate( 'd-M-Y H:i:s', $now - 30 ) . ' UTC';
$real = $dir . '/real.log';
file_put_contents( $real, "[{$ts}] PHP Warning:  Something in " . ABSPATH . "wp-includes/load.php on line 3\n" );

$env = function ( $over ) use ( $dir ) {
	return new ErrorLog( array_merge( array(
		'wp_debug_log'   => true,
		'ini_cfg'        => false,
		'ini_runtime'    => $dir . '/debug.log',
		'secrets'        => array(),
		'abspath'        => ABSPATH,
		'content_dir'    => $dir,
		'forbidden_dirs' => array( WP_PLUGIN_DIR, get_theme_root() ),
		'wp_config'      => ABSPATH . 'wp-config.php',
	), $over ) );
};

symlink( $real, $dir . '/debug.log' );
$r = $env( array() )->read( array(), $now );
sdk_agent_check( 'symlinked debug.log returns log_unavailable', false === $r['available'] && 'log_unavailable' === $r['reason'] );
unlink( $dir . '/debug.log' );
copy( $real, $dir . '/debug.log' );
$r = $env( array() )->read( array(), $now );
sdk_agent_check( 'regular debug.log is read', true === $r['available'] && 1 === count( $r['entries'] ) && 'wp_debug_log' === $r['source'], wp_json_encode( $r, JSON_UNESCAPED_SLASHES ) );

$r = $env( array( 'wp_debug_log' => ABSPATH . 'wp-config.php', 'ini_runtime' => ABSPATH . 'wp-config.php' ) )->read( array(), $now );
sdk_agent_check( 'WP_DEBUG_LOG set to wp-config.php returns log_unavailable', false === $r['available'] );

$r = $env( array( 'ini_runtime' => $dir . '/elsewhere.log' ) )->read( array(), $now );
sdk_agent_check( 'runtime error_log pointed elsewhere returns log_unavailable', false === $r['available'] );

ini_set( 'error_log', $dir . '/elsewhere.log' );
$live = sdk_run( 'tl-php-errors' );
sdk_agent_check( 'runtime ini_set( error_log ) to another file: live operation returns log_unavailable', $live['ok'] && false === $live['value']->available, wp_json_encode( $live ) );

$plugin_log = WP_PLUGIN_DIR . '/acme-support/sdk-agent-test.log';
$r = $env( array( 'wp_debug_log' => $plugin_log, 'ini_runtime' => $plugin_log ) )->read( array(), $now );
sdk_agent_check( 'a log inside the plugins directory returns log_unavailable', false === $r['available'] );

// --- 50 MB log.
$big = $dir . '/big/debug.log';
@mkdir( $dir . '/big' );
$fh   = fopen( $big, 'wb' );
$line = "[{$ts}] PHP Notice:  Filler line " . str_repeat( 'z', 100 ) . "\n";
$chunk = str_repeat( $line, 10000 );
while ( ftell( $fh ) < 50 * 1024 * 1024 ) {
	fwrite( $fh, $chunk );
}
fclose( $fh );
$t0 = microtime( true );
$r  = $env( array( 'content_dir' => $dir . '/big', 'ini_runtime' => $big ) )->read( array(), $now );
$t  = microtime( true ) - $t0;
sdk_agent_check( '50 MB log: reads at most 512 KB and stays under the deadline', $r['available'] && $r['lines_scanned'] <= (int) ceil( 524288 / strlen( $line ) ) + 1 && $t < 5, sprintf( 'size=%d lines=%d t=%.2fs', filesize( $big ), $r['lines_scanned'], $t ) );
echo sprintf( "      (50 MB log: %d lines scanned in %.3fs)\n", $r['lines_scanned'], $t );
unlink( $big );

// --- cleaning.
$secret_pw = 'Pw-' . wp_generate_password( 20, false );
$salt      = 'salt-' . wp_generate_password( 40, false );
$lines     = array(
	"[{$ts}] PHP Warning:  db pass {$secret_pw} and salt {$salt} here",
	"[{$ts}] PHP Warning:  stripe sk_live_51HabcdefGHIJKLmnop aws AKIAABCDEFGHIJKLMNOP done",
	"[{$ts}] PHP Warning:  jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U end",
	"[{$ts}] PHP Warning:  header Authorization: Bearer abc.def-ghi_jkl123 end",
	"[{$ts}] PHP Warning:  mail jane.doe@example.org card 4111111111111111 ip 203.0.113.9 v6 2001:db8::1 end",
	"[{$ts}] PHP Warning:  url https://user:pw@shop.example.com/cart?session=abc#frag end",
	"[{$ts}] PHP Warning:  " . str_repeat( 'p', 985 ) . " {$secret_pw} tail",
	"[{$ts}] WordPress database error Table 'x.wp_users' doesn't exist for query SELECT * FROM wp_users WHERE user_email = 'leak@example.org' made by require('wp-blog-header.php'), wp, WP->main",
	"[{$ts}] PHP Fatal error:  Uncaught Error: boom in " . ABSPATH . "wp-content/plugins/x/y.php:12",
	'Stack trace:',
	'#0 ' . ABSPATH . "wp-includes/class-wp-hook.php(324): do_thing('customer-secret-arg', Object(WP_User))",
	'#1 /srv/other/lib/a/b/c.php(9): other(Array)',
	"[{$ts}] PHP Warning:  api_key=abcdef12345 and \"password\": \"hunter2\" and token: zzz end",
	"[{$ts}] PHP Notice:  hex 0123456789abcdef0123456789abcdef01 and b64 QWxhZGRpbjpvcGVuIHNlc2FtZQQWxhZGRpbjpvcGVuIHNlc2Ft end",
);
file_put_contents( $dir . '/debug.log', implode( "\n", $lines ) . "\n" );
$r    = $env( array( 'secrets' => array( $secret_pw, $salt ) ) )->read( array( 'max_entries' => 100 ), $now );
$json = wp_json_encode( $r, JSON_UNESCAPED_SLASHES );
$leaks = array( $secret_pw, $salt, 'sk_live_51', 'AKIAABCDEFGHIJKLMNOP', 'eyJhbGciOiJIUzI1NiJ9', 'abc.def-ghi_jkl123', 'jane.doe', '4111111111111111', '203.0.113.9', '2001:db8::1', 'user:pw', 'session=abc', 'frag', 'SELECT', 'leak@example.org', 'customer-secret-arg', 'Object(WP_User)', 'hunter2', 'abcdef12345', '0123456789abcdef0123456789abcdef01', 'QWxhZGRpbjpvcGVuIHNlc2FtZQ' );
$found = array();
foreach ( $leaks as $needle ) {
	if ( false !== strpos( $json, $needle ) ) {
		$found[] = $needle;
	}
}
sdk_agent_check( 'cleaning: no secret, key, token, email, card, IP, SQL or frame argument survives', array() === $found, implode( ' | ', $found ) );
sdk_agent_check( 'cleaning: secret split across the 1,000-character limit is removed', false === strpos( $json, substr( $secret_pw, 0, 8 ) ) );
sdk_agent_check( 'cleaning: database error keeps the calling functions', false !== strpos( $json, 'made by require' ) );
sdk_agent_check( 'cleaning: frame arguments become (...)', false !== strpos( $json, 'do_thing(...)' ) );
sdk_agent_check( 'cleaning: ABSPATH becomes ./ and other paths keep two segments', false !== strpos( $json, './wp-content/plugins/x/y.php' ) && false !== strpos( $json, '[path]/b/c.php' ) );
sdk_agent_check( 'cleaning: no ABSPATH or absolute path in output', sdk_no_paths( $json ), $json );
sdk_agent_check( 'cleaning: URL host and path kept', false !== strpos( $json, 'https://shop.example.com/cart' ) );
foreach ( $r['entries'] as $e ) {
	foreach ( explode( "\n", $e['message'] ) as $l ) {
		if ( mb_strlen( $l ) > 1000 ) {
			sdk_agent_check( 'cleaning: lines capped at 1,000 characters', false );
		}
	}
}
$f = $env( array() )->read( array( 'contains' => 'boom' ), $now );
sdk_agent_check( 'contains filter matches after cleaning', 1 === count( $f['entries'] ) && 'fatal' === $f['entries'][0]['level'] );
$old = gmdate( 'd-M-Y H:i:s', $now - 7200 ) . ' UTC';
file_put_contents( $dir . '/debug.log', "[{$old}] PHP Warning:  old\n[{$ts}] PHP Warning:  new\n[{$ts}] PHP Warning:  new\nrandom line\n" );
$f = $env( array() )->read( array( 'since_minutes' => 60 ), $now );
sdk_agent_check( 'old lines dropped, duplicates merged and counted', 1 === count( $f['entries'] ) && 2 === $f['entries'][0]['count'], wp_json_encode( $f ) );

// --- php.ini log shared with another site.
$shared = $dir . '/shared.log';
file_put_contents( $shared, implode( "\n", array(
	"[{$ts}] PHP Warning:  ours in " . ABSPATH . 'wp-includes/load.php on line 1',
	"[{$ts}] PHP Warning:  theirs in /srv/othersite/wp-includes/load.php on line 1",
	"[{$ts}] PHP Warning:  no path at all",
) ) . "\n" );
$r = $env( array( 'wp_debug_log' => null, 'ini_cfg' => $shared, 'ini_runtime' => $shared ) )->read( array(), $now );
$j = wp_json_encode( $r, JSON_UNESCAPED_SLASHES );
sdk_agent_check( 'php.ini log: only lines whose paths are inside this site', 'php_ini' === $r['source'] && 1 === count( $r['entries'] ) && false !== strpos( $j, 'ours' ) && false === strpos( $j, 'theirs' ), $j );

// --- invalid UTF-8 and a 2 MB line with no newline.
file_put_contents( $dir . '/debug.log', "[{$ts}] PHP Warning:  bad \xC3\x28 bytes \x00\x07 here\n" . str_repeat( 'q', 2 * 1024 * 1024 ) );
$r = $env( array() )->read( array(), $now );
$j = wp_json_encode( $r, JSON_UNESCAPED_SLASHES );
sdk_agent_check( 'invalid UTF-8 and a 2 MB line: no failure, output within caps', is_string( $j ) && $r['available'] && strlen( $j ) < 65536, strlen( (string) $j ) );
file_put_contents( $dir . '/debug.log', "[{$ts}] PHP Warning:  bad \xC3\x28 bytes \x00\x07 here\n" );
$r = $env( array() )->read( array(), $now );
sdk_agent_check( 'invalid UTF-8 scrubbed and control characters removed', 1 === count( $r['entries'] ) && false === strpos( $r['entries'][0]['message'], "\x00" ) && false !== wp_json_encode( $r, JSON_UNESCAPED_SLASHES ) );

// --- output cap: 100 large distinct entries.
$many = '';
for ( $i = 0; $i < 100; $i++ ) {
	$many .= "[{$ts}] PHP Warning:  entry {$i} " . str_repeat( 'w ', 450 ) . "\n";
}
file_put_contents( $dir . '/debug.log', $many );
$r = $env( array() )->read( array( 'max_entries' => 100 ), $now );
sdk_agent_check( 'output stays under 64 KB and is marked truncated', strlen( wp_json_encode( $r, JSON_UNESCAPED_SLASHES ) ) <= 65536 && true === $r['truncated'], strlen( wp_json_encode( $r, JSON_UNESCAPED_SLASHES ) ) );

array_map( 'unlink', glob( $dir . '/*.log' ) );
@rmdir( $dir . '/big' );
@rmdir( $dir );

echo "      multisite checks not run: the local customer site is single-site\n";
sdk_agent_summary();
