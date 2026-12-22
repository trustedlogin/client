<?php
/**
 * Integration test for the dashboard notice shown when a support login is
 * skipped because the visitor is already signed in.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class TrustedLoginFormLoginOutcomeNoticeTest extends WP_UnitTestCase {

	/**
	 * Starts an integration the way a vendor's plugin does on an admin page.
	 *
	 * @param string $ns Namespace.
	 *
	 * @return Client
	 */
	private function start_integration( $ns ) {
		return new Client(
			new Config(
				array(
					'role'   => 'editor',
					'auth'   => array(
						'api_key' => '0123456789abcdef',
					),
					'vendor' => array(
						'namespace'   => $ns,
						'title'       => $ns,
						'email'       => 'support+' . $ns . '@example.test',
						'website'     => 'https://' . $ns . '.example.test',
						'support_url' => 'https://' . $ns . '.example.test/support/',
					),
				)
			)
		);
	}

	/**
	 * Returns the login-outcome callbacks hooked to `admin_notices`.
	 *
	 * @return callable[]
	 */
	private function login_outcome_callbacks() {
		global $wp_filter;

		$found = array();

		foreach ( $wp_filter['admin_notices']->callbacks as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$is_notice = is_array( $callback['function'] )
					&& $callback['function'][0] instanceof Form
					&& 'admin_notice_login_outcome' === $callback['function'][1];

				if ( $is_notice ) {
					$found[] = $callback['function'];
				}
			}
		}

		return $found;
	}

	/**
	 * Every integration hooks the notice, and its text is the same for all of them.
	 * The page remembers that it printed the notice, so the test needs its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_already_signed_in_notice_is_printed_once_when_two_integrations_are_active() {
		$admin_id = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Site Owner',
			)
		);
		wp_set_current_user( $admin_id );
		set_current_screen( 'dashboard' );

		$this->start_integration( 'notice-vendor-a' );
		$this->start_integration( 'notice-vendor-b' );

		$callbacks = $this->login_outcome_callbacks();
		$this->assertCount( 2, $callbacks, 'fixture: each integration must hook the notice' );

		$_GET['tl_notice'] = 'already_logged_in';
		ob_start();

		try {
			foreach ( $callbacks as $callback ) {
				call_user_func( $callback );
			}
		} finally {
			$html = ob_get_clean();
			unset( $_GET['tl_notice'] );
		}

		$this->assertSame( 1, substr_count( $html, 'You were already signed in as Site Owner' ) );
	}
}
