<?php
/**
 * WordPress test settings for a run that shares its database with other runs.
 *
 * Loads the settings of the WordPress test library, then gives the run named in TEST_TOKEN its own tables.
 * tests/bootstrap.php selects this file when TEST_TOKEN is set.
 *
 * @package Trustedlogin_Client
 */

$_tl_tests_dir = getenv( 'WP_TESTS_DIR' );

if ( ! $_tl_tests_dir ) {
	$_tl_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

$_tl_settings = $_tl_tests_dir . '/wp-tests-config.php';

// A wordpress-develop checkout keeps the settings in its root, two folders above tests/phpunit.
if ( ! file_exists( $_tl_settings ) ) {
	$_tl_settings = dirname( dirname( $_tl_tests_dir ) ) . '/wp-tests-config.php';
}

if ( ! file_exists( $_tl_settings ) ) {
	echo "Could not find wp-tests-config.php for $_tl_tests_dir." . PHP_EOL;
	exit( 1 );
}

require_once $_tl_settings;

$table_prefix = 'wptests_' . preg_replace( '/[^a-z0-9]/i', '', (string) getenv( 'TEST_TOKEN' ) ) . '_';
