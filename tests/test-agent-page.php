<?php
/**
 * The addresses of the Grant Support Access page and of the agent forms on it.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * A vendor can turn the SDK's menu off and print the form on a page of its own.
 *
 * @group agent
 */
class TrustedLoginAgentPageTest extends AgentTestCase {

	const VENDOR_PAGE = '/wp-admin/admin.php?page=vendor-help&tab=support';

	/**
	 * Starts the vendor's plugin without the SDK's menu.
	 */
	private function turn_menu_off() {
		$this->client = AgentSite::start( array(), array( 'menu' => array( 'slug' => false ) ) );
		$this->agent  = AgentSite::agent();
	}

	public function test_the_agent_buttons_post_to_an_address_that_always_exists() {
		$this->turn_menu_off();
		$this->mint();

		$html = $this->agent->screen()->top_html( array(), '' );

		preg_match_all( '/<form method="post" action="([^"]*)">/', $html, $forms );
		preg_match_all( '/<input type="hidden" name="action" value="([^"]*)"/', $html, $actions );

		$this->assertCount( 3, $forms[1], 'Pause, End and End all.' );
		$this->assertSame( array( admin_url( 'admin-post.php' ) ), array_unique( $forms[1] ) );
		$this->assertSame( array( 'trustedlogin_agent_acme-support' ), array_unique( $actions[1] ) );
		$this->assertTrue( has_action( 'admin_post_' . $actions[1][0] ) );
	}

	public function test_a_button_goes_back_to_the_page_it_was_on() {
		$this->turn_menu_off();

		$grant = $this->mint();
		$page  = $this->post_agent_form( 'pause', $grant['id'], array( '_wp_http_referer' => self::VENDOR_PAGE ) );

		$this->assertSame( self::VENDOR_PAGE, $page );
		$this->assertSame( 'paused', $this->grant_row( $grant['id'] )['status'] );

		$revoked = self::VENDOR_PAGE . '&revoke-tl=acme-support&_wpnonce=abc&tl_req=x&tl_sig=y';

		$this->assertSame( self::VENDOR_PAGE, $this->post_agent_form( 'end', $grant['id'], array( '_wp_http_referer' => $revoked ) ), 'Going back repeats nothing.' );
	}

	public function test_a_button_never_leads_to_another_site() {
		$page = $this->post_agent_form( 'end', $this->mint()['id'], array( '_wp_http_referer' => 'https://evil.example/' ) );

		$this->assertStringStartsWith( admin_url( 'admin.php?page=grant-acme-support-access' ), $page );
	}

	public function test_a_button_pressed_after_the_login_expired_leads_to_the_login_page() {
		$grant = $this->mint();
		wp_set_current_user( 0 );

		$page = $this->post_agent_form( 'end', $grant['id'], array( '_wp_http_referer' => self::VENDOR_PAGE ) );

		$this->assertSame( wp_login_url( self::VENDOR_PAGE ), $page );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
	}

	public function test_the_end_email_links_to_the_page_where_access_was_given() {
		$this->turn_menu_off();

		$_SERVER['HTTP_REFERER'] = AgentSite::HOME . self::VENDOR_PAGE . '&revoke-tl=acme-support';
		$this->grant_with_agent();
		$this->client->revoke_access( 'all' );
		$this->agent->send_end_emails();

		$this->assertStringEndsWith( ': ' . AgentSite::HOME . self::VENDOR_PAGE, $this->mails[0]['message'] );
	}

	public function test_without_a_menu_no_link_leads_to_a_page_that_does_not_exist() {
		$this->turn_menu_off();

		$this->assertSame( admin_url(), $this->agent->screen()->page_url() );
	}

	public function test_the_popup_on_the_login_page_is_not_where_links_lead() {
		$this->turn_menu_off();

		$_SERVER['HTTP_REFERER'] = AgentSite::HOME . '/wp-login.php?action=trustedlogin&ns=acme-support';
		$this->grant_with_agent();

		$this->assertSame( admin_url(), $this->agent->screen()->page_url() );
	}

	public function test_with_a_menu_links_lead_to_the_page_in_it() {
		$_SERVER['HTTP_REFERER'] = AgentSite::HOME . self::VENDOR_PAGE;
		$this->grant_with_agent();

		$this->assertSame( admin_url( 'admin.php?page=grant-acme-support-access' ), $this->agent->screen()->page_url() );
	}
}
