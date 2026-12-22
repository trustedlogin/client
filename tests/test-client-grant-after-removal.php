<?php
/**
 * Granting access again after a site administrator removed the support user on the Users screen.
 *
 * On multisite, WordPress only takes the user off the site. The account stays on the network,
 * with the email address the next support user needs.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use WP_UnitTestCase;

class ClientGrantAfterRemovalTest extends WP_UnitTestCase {

	const NS = 'removal-vendor';

	public function setUp(): void {
		parent::setUp();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'On a single site, removing a user deletes the account.' );
		}

		add_filter( 'trustedlogin/' . self::NS . '/meets_ssl_requirement', '__return_true' );
		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );

		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin );
		wp_set_current_user( $admin );
	}

	/**
	 * Answers for TrustedLogin and the vendor's website, so no test reaches the network.
	 *
	 * @param false|array|\WP_Error $pre  Response set by an earlier callback.
	 * @param array                 $args Request arguments.
	 * @param string                $url  Request URL.
	 *
	 * @return array
	 */
	public function answer_request( $pre, $args, $url ) {
		$is_key = false !== strpos( $url, 'public_key' );

		return array(
			'response' => array(
				'code'    => 200,
				'message' => '',
			),
			'body'     => $is_key ? '{"publicKey":"' . str_repeat( 'ab', 32 ) . '"}' : '{"success":true}',
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Vendor email addresses: the same on every site, or with a part that differs for each site.
	 *
	 * @return array
	 */
	public function provide_emails() {
		return array(
			'plain'     => array( 'support@removal-vendor.example.test' ),
			'with hash' => array( 'support+{hash}@removal-vendor.example.test' ),
		);
	}

	/**
	 * Presses Grant on the current site.
	 *
	 * @param string $email Vendor email.
	 *
	 * @return array|\WP_Error
	 */
	private function grant( $email ) {
		$config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array( 'api_key' => '0123456789abcdef' ),
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => 'Removal Vendor',
					'email'       => $email,
					'website'     => 'https://removal-vendor.example.test',
					'support_url' => 'https://removal-vendor.example.test/support/',
				),
			)
		);

		$client = new Client( $config, false );

		return $client->grant_access();
	}

	/**
	 * Fails unless a grant's support user can log in to the current site.
	 *
	 * @param array|\WP_Error $grant Result of a grant.
	 */
	private function assert_can_log_in( $grant ) {
		$this->assertIsArray( $grant, is_wp_error( $grant ) ? $grant->get_error_message() : '' );

		$config       = new Config( array( 'vendor' => array( 'namespace' => self::NS ) ) );
		$support_user = new SupportUser( $config, new Logging( $config ) );
		$user         = $support_user->get( $grant['identifier'] );

		$this->assertInstanceOf( 'WP_User', $user, 'The support user is on this site.' );
		$this->assertSame( $grant['user_id'], $user->ID );
		$this->assertContains( self::NS . '-support', $user->roles );
		$this->assertTrue( $support_user->is_active( $user ) );
	}

	/**
	 * @dataProvider provide_emails
	 */
	public function test_access_can_be_granted_again_after_the_support_user_was_removed( $email ) {
		$first = $this->grant( $email );
		$this->assert_can_log_in( $first );

		remove_user_from_blog( $first['user_id'], get_current_blog_id() );
		$this->assertInstanceOf( 'WP_User', get_userdata( $first['user_id'] ), 'fixture: the account is still on the network' );

		$this->assert_can_log_in( $this->grant( $email ) );
	}

	/**
	 * @dataProvider provide_emails
	 */
	public function test_a_removed_support_user_who_is_a_member_of_another_site_is_added_back( $email ) {
		$other = self::factory()->blog->create();
		$first = $this->grant( $email );

		add_user_to_blog( $other, $first['user_id'], 'subscriber' );
		remove_user_from_blog( $first['user_id'], get_current_blog_id() );

		$second = $this->grant( $email );

		$this->assert_can_log_in( $second );
		$this->assertSame( $first['user_id'], $second['user_id'] );
		$this->assertTrue( is_user_member_of_blog( $first['user_id'], $other ), 'The other membership stays.' );
	}

	public function test_a_support_user_with_access_to_another_site_keeps_that_access() {
		$email = $this->provide_emails()['plain'][0];
		$other = self::factory()->blog->create();

		switch_to_blog( $other );
		$there = $this->grant( $email );
		restore_current_blog();

		$here = $this->grant( $email );

		$this->assertWPError( $here );
		$this->assertSame( 'email_exists', $here->get_error_code() );

		switch_to_blog( $other );
		$this->assert_can_log_in( $there );
		restore_current_blog();
	}

	public function test_another_persons_account_is_never_used_or_deleted() {
		$email  = $this->provide_emails()['plain'][0];
		$person = self::factory()->user->create( array( 'user_email' => $email ) );
		remove_user_from_blog( $person, get_current_blog_id() );

		$grant = $this->grant( $email );

		$this->assertWPError( $grant );
		$this->assertSame( 'email_exists', $grant->get_error_code() );
		$this->assertInstanceOf( 'WP_User', get_userdata( $person ) );
		$this->assertFalse( is_user_member_of_blog( $person, get_current_blog_id() ) );
	}
}
