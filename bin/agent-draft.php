<?php
/**
 * Writes a draft of the setting `agent/can_read` for your plugin.
 *
 * Run it on a test site where the plugin is active and has some data, with the
 * folder of your plugin:
 *
 *     wp eval-file vendor/trustedlogin/client/bin/agent-draft.php your-plugin
 *
 * It changes nothing, and prints names and no values. See docs/agent-access.md.
 *
 * @package TrustedLogin\Client
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	exit;
}

call_user_func(
	function ( $plugin ) {
		$folder = WP_PLUGIN_DIR . '/' . basename( $plugin );
		$draft  = '';
		$error  = 'Give the folder of your plugin, such as your-plugin.';

		if ( preg_match( '/^\w[\w.-]*$/D', basename( $plugin ) ) && is_dir( $folder ) ) {
			foreach ( array( 'LogCleaner', 'SecretName', 'CustomCode', 'Draft' ) as $name ) {
				if ( ! class_exists( 'TrustedLogin\Agent\\' . $name ) ) {
					require __DIR__ . '/../src/Agent/' . $name . '.php';
				}
			}

			$writer = new TrustedLogin\Agent\Draft( $folder );
			$draft  = $writer->text();
			$error  = 'No hooks were found in the code of this plugin, so nothing says how its names start.';
		}

		if ( '' === $draft ) {
			fwrite( STDERR, $error . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The terminal.
			exit( 1 );
		}

		echo $draft; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PHP code for the terminal.
	},
	isset( $args[0] ) ? (string) $args[0] : ''
);
