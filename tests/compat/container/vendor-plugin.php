<?php
/**
 * Plugin Name: Pro Block Builder
 *
 * Bundles the SDK the way a vendor does. Catches the exception its constructor throws only when a check turns TrustedLogin off.
 *
 * @package TrustedLogin\Client
 */

require '/cache/random_compat/lib/random.php';

// WordPress 5.2 and newer have their own copy, and two versions of it can't load together.
if ( ! file_exists( ABSPATH . WPINC . '/sodium_compat/autoload.php' ) ) {
	require '/cache/sodium_compat/autoload.php';
}

// Two plugins from one vendor can share a PHP prefix: the active one has already loaded its own, older SupportUser.
if ( defined( 'COMPAT_OLDER_SUPPORT_USER' ) ) {
	require '/cache/client-1.11.0/src/SupportUser.php';
}

if ( defined( 'COMPAT_OLDER_CRON' ) ) {
	require '/cache/client-1.11.0/src/Cron.php';
}

spl_autoload_register(
	function ( $class_name ) {
		$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class_name, strlen( 'TrustedLogin\\' ) ) ) . '.php';

		if ( 0 === strpos( $class_name, 'TrustedLogin\\' ) && file_exists( $file ) ) {
			require $file;
		}
	}
);

/**
 * Returns the configuration.
 *
 * @return TrustedLogin\Config
 */
function pro_block_builder_config() {
	return new TrustedLogin\Config(
		array(
			'auth'    => array( 'api_key' => '0123456789abcdef' ),
			'role'    => 'editor',
			'logging' => array( 'enabled' => true ),
			'agent'   => array( 'enabled' => true ),
			'vendor'  => array(
				'namespace'   => 'pro-block-builder',
				'title'       => 'Pro Block Builder',
				'email'       => 'support@example.com',
				'website'     => 'https://example.com',
				'support_url' => 'https://example.com/support/',
			),
		)
	);
}

// The site can't reach the internet, so the vendor's public key is already known.
add_filter(
	'pre_transient_tl_pro-block-builder_vendor_public_key',
	function () {
		return str_repeat( 'ab', 32 );
	}
);

try {
	new TrustedLogin\Client( pro_block_builder_config() );
} catch ( Exception $exception ) {
	if ( ! defined( 'TRUSTEDLOGIN_DISABLE' ) ) {
		throw $exception;
	}
}
