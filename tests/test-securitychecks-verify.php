<?php
/**
 * Integration tests for the question SecurityChecks::verify() asks TrustedLogin before a support login.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

use TrustedLogin\Tests\Helpers\SupportUserFixtureTrait;
use WP_UnitTestCase;

require_once __DIR__ . '/Helpers/SupportUserFixtureTrait.php';

class TrustedLoginSecurityChecksVerifyTest extends WP_UnitTestCase {

	use SupportUserFixtureTrait;

	const NS = 'verify-vendor';

	const API_URL = 'https://trustedlogin.example.test/api/v1/';

	/** @var Config */
	private $config;

	/** @var SecurityChecks */
	private $checks;

	/** @var \ArrayObject Requests sent to TrustedLogin: method, url and decoded body. */
	private $requests;

	/** @var array|\WP_Error What TrustedLogin answers. */
	private $answer;

	public function setUp(): void {
		parent::setUp();

		$this->config = new Config(
			array(
				'role'   => 'editor',
				'auth'   => array(
					'api_key' => '0123456789abcdef',
				),
				'vendor' => array(
					'namespace'   => self::NS,
					'title'       => 'Verify Vendor',
					'email'       => 'support@verify-vendor.example.test',
					'website'     => 'https://verify-vendor.example.test',
					'support_url' => 'https://verify-vendor.example.test/support/',
				),
			)
		);

		$this->checks   = new SecurityChecks( $this->config, new Logging( $this->config ) );
		$this->requests = new \ArrayObject();
		$this->answer   = self::response( 204, '' );

		add_filter( 'pre_http_request', array( $this, 'answer_request' ), 10, 3 );
		add_filter( 'trustedlogin/' . self::NS . '/api_url', array( $this, 'api_url' ) );

		// wp-env runs as a local site, which skips the lockdown and repeated-attempt checks.
		add_filter( 'trustedlogin/' . self::NS . '/in_local_development', '__return_false' );

		Utils::delete_transient( 'tl-' . self::NS . '-used_accesskeys' );
		Utils::delete_transient( 'tl-' . self::NS . '-in_lockdown' );
	}

	/**
	 * Records a request to TrustedLogin and returns the answer set by the test.
	 *
	 * @param mixed  $preempt Unused.
	 * @param array  $args    Request arguments.
	 * @param string $url     Request URL.
	 *
	 * @return array|\WP_Error
	 */
	public function answer_request( $preempt, $args, $url ) {
		$this->requests[] = array(
			'method' => $args['method'],
			'url'    => $url,
			'body'   => isset( $args['body'] ) ? json_decode( $args['body'], true ) : null,
		);

		return $this->answer;
	}

	/**
	 * @return string
	 */
	public function api_url() {
		return self::API_URL;
	}

	/**
	 * @param int    $code HTTP status.
	 * @param string $body Response body.
	 *
	 * @return array
	 */
	private static function response( $code, $body ) {
		return array(
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'body'     => $body,
			'headers'  => array(),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Returns the ID TrustedLogin knows a support user's grant by.
	 *
	 * @param int $user_id Support user ID.
	 *
	 * @return string
	 */
	private function grant_id( $user_id ) {
		$endpoint  = new Endpoint( $this->config, new Logging( $this->config ) );
		$site_hash = get_user_option( 'tl_' . self::NS . '_site_hash', $user_id );

		return $endpoint->generate_secret_id( $site_hash );
	}

	/**
	 * @return array[]
	 */
	public function provide_answers_that_confirm() {
		return array(
			'no content, as the service answers' => array( self::response( 204, '' ) ),
			'a body that says so'                => array( self::response( 200, '{"verified":true}' ) ),
		);
	}

	/**
	 * @covers \TrustedLogin\SecurityChecks::verify
	 *
	 * @dataProvider provide_answers_that_confirm
	 *
	 * @param array $answer What TrustedLogin answers.
	 */
	public function test_a_login_is_accepted_once_trustedlogin_confirms_the_grant_of_that_user( $answer ) {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );
		list( $other_user_id )        = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		update_user_option( $other_user_id, 'tl_' . self::NS . '_site_hash', str_repeat( 'c', 32 ), true );

		$this->answer = $answer;
		$grant_id     = $this->grant_id( $user_id );

		$this->assertNotSame( $grant_id, $this->grant_id( $other_user_id ), 'fixture: the two grants have different IDs' );

		$result = $this->checks->verify( $identifier );

		$this->assertTrue( $result );
		$this->assertCount( 1, $this->requests, 'TrustedLogin is asked once' );
		$this->assertSame( 'POST', $this->requests[0]['method'] );
		$this->assertSame( self::API_URL . 'sites/' . $grant_id . '/verify-identifier', $this->requests[0]['url'] );
		$this->assertSame( get_site_url(), $this->requests[0]['body']['site_url'] );
	}

	/**
	 * @covers \TrustedLogin\SecurityChecks::verify
	 *
	 * @dataProvider provide_answers_that_do_not_confirm
	 *
	 * @param array|\WP_Error $answer        What TrustedLogin answers.
	 * @param string          $expected_code Error code the login is refused with.
	 */
	public function test_a_login_is_refused_when_trustedlogin_does_not_confirm_the_grant( $answer, $expected_code ) {
		list( $user_id, $identifier ) = $this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$this->answer = $answer;

		$result = $this->checks->verify( $identifier );

		$this->assertWPError( $result );
		$this->assertSame( $expected_code, $result->get_error_code() );
		$this->assertCount( 1, $this->requests, 'the refusal comes from the answer of TrustedLogin' );
		$this->assertSame( self::API_URL . 'sites/' . $this->grant_id( $user_id ) . '/verify-identifier', $this->requests[0]['url'] );
	}

	/**
	 * @return array[]
	 */
	public function provide_answers_that_do_not_confirm() {
		return array(
			'the grant is unknown'       => array( self::response( 404, '{"error":"Secret ID unknown"}' ), 'not_found' ),
			'the vendor paused access'   => array( self::response( 423, '{"error":"Pause mode activated"}' ), 'unable_to_verify' ),
			'a status with no rule'      => array( self::response( 410, '{"error":"Expired grant."}' ), 'unexpected_response_code' ),
			'the service has an error'   => array( self::response( 503, '' ), 'unavailable' ),
			'the service is unreachable' => array( new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 'http_request_failed' ),
		);
	}

	/**
	 * @covers \TrustedLogin\SecurityChecks::verify
	 */
	public function test_an_identifier_without_a_grant_is_refused_before_trustedlogin_is_asked() {
		$this->seed_support_user( self::NS, time() + DAY_IN_SECONDS );

		$result = $this->checks->verify( md5( 'no grant uses this identifier' ) );

		$this->assertWPError( $result );
		$this->assertSame( 'user_not_found', $result->get_error_code() );
		$this->assertCount( 0, $this->requests );
	}
}
