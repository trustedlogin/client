<?php
/**
 * Class Compatibility
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2026 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hooks into other plugins so TrustedLogin keeps working alongside them.
 *
 * Add each plugin's hooks here, with the plugin's name and why the hook is needed.
 *
 * @since 1.12.0
 */
final class Compatibility {

	/**
	 * Form instance.
	 *
	 * @since 1.12.0
	 *
	 * @var Form
	 */
	private $form;

	/**
	 * Compatibility constructor.
	 *
	 * @since 1.12.0
	 *
	 * @param Form $form Form instance.
	 */
	public function __construct( Form $form ) {
		$this->form = $form;
	}

	/**
	 * Adds the hooks for every supported plugin.
	 *
	 * @since 1.12.0
	 *
	 * @return void
	 */
	public function init() {
		$this->hidden_login_plugins();
	}

	/**
	 * Plugins that move the login page and serve a 404 for wp-login.php.
	 *
	 * The vendor's Grant Access popup opens wp-login.php, so on these sites the grant screen only shows after
	 * {@see Form::get_login_screen_redirect_url()} sends a logged-in admin to the moved login page. Each plugin
	 * fires an action just before it serves the 404.
	 *
	 * @since 1.12.0
	 *
	 * @return void
	 */
	private function hidden_login_plugins() {

		// WPS Hide Login. Admin::login_init() already redirects at init priority 1; this hook also covers a Client
		// created after that has run.
		add_action( 'wps_hide_login_before_redirect', array( $this->form, 'maybe_redirect_to_login_screen' ), 1, 0 );

		// All In One WP Security, "Rename login page". It serves the 404 from its wp_loaded handler, while
		// $pagenow is still wp-login.php.
		add_action( 'aios_before_set_404', array( $this->form, 'maybe_redirect_blocked_login_request' ), 1, 0 );
	}
}
