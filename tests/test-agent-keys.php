<?php
/**
 * The list of the vendor's signing keys.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Codec;
use TrustedLogin\Agent\Keys;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Whoever controls this list can sign calls, so the site takes it only from the vendor's own website.
 *
 * @group agent
 */
class TrustedLoginAgentKeysTest extends AgentTestCase {

	const LIST_PATH = '/?rest_route=/trustedlogin/v1/signature_keys';

	/**
	 * Requests the site sent.
	 *
	 * @var array[]
	 */
	private $sent = array();

	/**
	 * Answers each request for the list with the next of these.
	 *
	 * @param array $answers Addresses to redirect to, or whole answers.
	 */
	private function vendor_answers( array $answers ) {
		$this->sent = array();

		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$answers ) {
				$this->sent[] = array(
					'url'  => urldecode( $url ),
					'args' => $args,
				);
				$answer       = array_shift( $answers );

				if ( ! is_string( $answer ) ) {
					return $answer;
				}

				$redirect            = AgentSite::response( 301, '' );
				$redirect['headers'] = array( 'location' => $answer );

				return $redirect;
			},
			PHP_INT_MAX,
			3
		);
	}

	/**
	 * Gives the vendor's website another address.
	 *
	 * @param string $address Address.
	 */
	private function move_vendor_to( $address ) {
		add_filter(
			'trustedlogin/' . AgentSite::NS . '/vendor/public_key/website',
			static function () use ( $address ) {
				return $address;
			}
		);
	}

	/**
	 * A list of keys as the vendor's site sends it.
	 *
	 * @param array $changes Changes to the list.
	 * @param array $key     Changes to its key.
	 *
	 * @return string JSON.
	 */
	private function key_list( array $changes = array(), array $key = array() ) {
		$listed = array(
			'id'         => $this->key['id'],
			'public_key' => $this->key['public_key'],
			'status'     => 'active',
		);
		$list   = array(
			'generated_at' => time(),
			'keys'         => array( array_merge( $listed, $key ) ),
		);

		return wp_json_encode( array_merge( $list, $changes ) );
	}

	private function fetch() {
		return $this->agent->keys()->fetch();
	}

	/**
	 * Fails unless fetching the list gives this error after this many requests.
	 *
	 * @param string $code     Error code.
	 * @param int    $requests Requests.
	 */
	private function assert_not_fetched( $code, $requests ) {
		$result = $this->fetch();

		$this->assertWPError( $result );
		$this->assertSame( $code, $result->get_error_code() );
		$this->assertCount( $requests, $this->sent );
	}

	/**
	 * @dataProvider addresses_without_https
	 */
	public function test_the_list_is_not_asked_for_without_https( $address ) {
		$this->move_vendor_to( $address );
		$this->vendor_answers( array( AgentSite::response( 200, $this->key_list() ) ) );

		$this->assert_not_fetched( 'key_list_not_https', 0 );
	}

	public function addresses_without_https() {
		return array(
			'http'       => array( 'http://tl-vendor.test' ),
			'no scheme'  => array( 'tl-vendor.test' ),
			'no address' => array( '' ),
		);
	}

	public function test_a_vendor_can_serve_the_list_at_another_route() {
		add_filter(
			'trustedlogin/' . AgentSite::NS . '/vendor/signature_keys/endpoint',
			static function () {
				return '/acme/v1/keys';
			}
		);
		$this->vendor_answers( array( AgentSite::response( 200, $this->key_list() ) ) );

		$this->assertIsArray( $this->fetch() );
		$this->assertSame( 'https://tl-vendor.test/?rest_route=/acme/v1/keys', $this->sent[0]['url'] );
	}

	/**
	 * @dataProvider redirects_to_the_same_website
	 */
	public function test_a_redirect_to_the_same_website_is_followed( $website, array $redirects ) {
		$this->move_vendor_to( $website );
		$this->vendor_answers( array_merge( $redirects, array( AgentSite::response( 200, $this->key_list() ) ) ) );

		$list = $this->fetch();

		$this->assertIsArray( $list );
		$this->assertSame( array( $this->key['id'] ), array_keys( $list['keys'] ) );
		$this->assertSame( array_merge( array( $website . self::LIST_PATH ), $redirects ), wp_list_pluck( $this->sent, 'url' ) );

		foreach ( $this->sent as $request ) {
			$this->assertSame( 0, $request['args']['redirection'], 'WordPress follows no redirect itself.' );
			$this->assertSame( 'application/json', $request['args']['headers']['Accept'] );
			$this->assertGreaterThan( 0, $request['args']['timeout'] );
			$this->assertLessThanOrEqual( Keys::FETCH_BUDGET, $request['args']['timeout'] );
		}
	}

	public function redirects_to_the_same_website() {
		$path = self::LIST_PATH;

		return array(
			'to www'                 => array( 'https://tl-vendor.test', array( "https://www.tl-vendor.test{$path}" ) ),
			'from www'               => array( 'https://www.tl-vendor.test', array( "https://tl-vendor.test{$path}" ) ),
			'in capitals'            => array( 'https://TL-Vendor.test', array( "HTTPS://WWW.TL-Vendor.test{$path}" ) ),
			'twice, to another path' => array( 'https://tl-vendor.test', array( "https://www.tl-vendor.test{$path}", "https://www.tl-vendor.test/en{$path}" ) ),
		);
	}

	/**
	 * @dataProvider redirects_to_somewhere_else
	 */
	public function test_a_redirect_to_somewhere_else_is_refused( $address ) {
		$this->vendor_answers( array( $address, AgentSite::response( 200, $this->key_list() ) ) );

		$this->assert_not_fetched( 'key_list_redirect_refused', 1 );
	}

	public function redirects_to_somewhere_else() {
		$path = self::LIST_PATH;

		return array(
			'no https'                    => array( "http://tl-vendor.test{$path}" ),
			'another website'             => array( "https://evil.test{$path}" ),
			'a longer name'               => array( "https://tl-vendor.test.evil.test{$path}" ),
			'a subdomain'                 => array( "https://user-pages.tl-vendor.test{$path}" ),
			'another port'                => array( "https://tl-vendor.test:8443{$path}" ),
			'a name before the address'   => array( "https://someone@tl-vendor.test{$path}" ),
			'an address without a scheme' => array( "//tl-vendor.test{$path}" ),
			'an address without a host'   => array( 'https:/x' ),
			'only a path'                 => array( $path ),
			'nothing'                     => array( '' ),
		);
	}

	public function test_the_site_stops_at_the_third_redirect() {
		$address = 'https://www.tl-vendor.test' . self::LIST_PATH;
		$this->vendor_answers( array( $address, $address, $address, AgentSite::response( 200, $this->key_list() ) ) );

		$this->assert_not_fetched( 'key_list_redirects', 3 );
	}

	public function test_redirects_share_the_time_of_one_request() {
		$this->vendor_answers( array( 'https://www.tl-vendor.test' . self::LIST_PATH, AgentSite::response( 200, $this->key_list() ) ) );
		add_filter(
			'http_request_args',
			static function ( $args ) {
				usleep( (int) ( Keys::FETCH_BUDGET * 1000000 ) );

				return $args;
			}
		);

		$this->assert_not_fetched( 'key_list_timeout', 1 );
	}

	/**
	 * @dataProvider answers_without_a_list
	 */
	public function test_only_a_successful_answer_gives_a_list( $status ) {
		$answer                        = AgentSite::response( $status, $this->key_list() );
		$answer['headers']['location'] = 'https://www.tl-vendor.test' . self::LIST_PATH;
		$stored                        = $this->agent->keys()->cached();
		$this->vendor_answers( array( $answer, AgentSite::response( 200, $this->key_list() ) ) );

		$this->assert_not_fetched( 'key_list_status', 1 );
		$this->assertSame( $stored, $this->agent->keys()->cached(), 'It is not stored.' );
	}

	public function answers_without_a_list() {
		return array(
			'201' => array( 201 ),
			'299' => array( 299 ),
			'400' => array( 400 ),
			'404' => array( 404 ),
			'503' => array( 503 ),
		);
	}

	public function test_a_request_that_fails_gives_its_own_error() {
		$this->vendor_answers( array( new WP_Error( 'http_request_failed', 'cURL error 28' ) ) );

		$this->assert_not_fetched( 'http_request_failed', 1 );
	}

	/**
	 * @dataProvider lists_with_a_mistake
	 */
	public function test_a_list_with_a_mistake_is_refused_whole( array $changes, array $key = array() ) {
		$list = Keys::parse( $this->key_list( $changes, $key ), time() );

		$this->assertWPError( $list );
		$this->assertSame( 'key_list_invalid', $list->get_error_code() );
	}

	public function lists_with_a_mistake() {
		return array(
			'no date'                       => array( array( 'generated_at' => null ) ),
			'a date that is text'           => array( array( 'generated_at' => (string) time() ) ),
			'no keys'                       => array( array( 'keys' => null ) ),
			'keys that are text'            => array( array( 'keys' => 'all' ) ),
			'a key that is text'            => array( array( 'keys' => array( 'key' ) ) ),
			'a key without an ID'           => array( array(), array( 'id' => null ) ),
			'a key without its text'        => array( array(), array( 'public_key' => null ) ),
			'a key without a status'        => array( array(), array( 'status' => null ) ),
			'an ID that is a list'          => array( array(), array( 'id' => array( 'x' ) ) ),
			'an ID that is too short'       => array( array(), array( 'id' => 'abcd' ) ),
			'the ID of another key'         => array( array(), array( 'id' => '0123456789abcdef' ) ),
			'a key that is not hexadecimal' => array( array(), array( 'public_key' => str_repeat( 'z', 64 ) ) ),
			'a key that is too long'        => array( array(), array( 'public_key' => str_repeat( 'ab', 33 ) ) ),
			'a status that is a list'       => array( array(), array( 'status' => array( 'active' ) ) ),
			'only a status nobody knows'    => array( array(), array( 'status' => 'trusted' ) ),
			'only a type nobody knows'      => array( array(), array( 'type' => 'ml-dsa' ) ),
			'an empty list'                 => array( array( 'keys' => array() ) ),
		);
	}

	public function test_what_a_newer_vendor_site_adds_to_the_list_is_skipped() {
		$known = json_decode( $this->key_list(), true )['keys'][0];
		$other = self::new_key();
		$later = array(
			'id'         => $other['id'],
			'public_key' => $other['public_key'],
			'status'     => 'suspended',
		);
		$list  = Keys::parse(
			$this->key_list(
				array(
					'max_handle_version' => 2,
					'keys'               => array(
						array( 'status' => 'suspended' ),
						array(
							'id'     => 'x',
							'status' => 'active',
							'type'   => 'ml-dsa',
						),
						$later,
						$known + array( 'type' => 'ed25519', 'since' => 1 ),
					),
				)
			),
			time()
		);

		$this->assertSame( array( $other['id'], $this->key['id'] ), array_map( 'strval', array_keys( $list['keys'] ) ) );
		$this->assertSame( 'active', Keys::status( $list, $this->key['id'], $this->key['public_key'] ) );
		$this->assertSame( Keys::UNKNOWN, Keys::status( $list, $other['id'], $other['public_key'] ), 'Not missing, which would end its grants.' );
		$this->assertSame( array( 'generated_at', 'keys' ), array_keys( $list ) );
	}

	/**
	 * @dataProvider texts_that_are_no_list
	 */
	public function test_a_page_that_is_no_list_is_refused( $text ) {
		$this->vendor_answers( array( AgentSite::response( 200, $text ) ) );

		$this->assert_not_fetched( 'key_list_invalid', 1 );
	}

	public function texts_that_are_no_list() {
		return array(
			'a web page' => array( '<html>Maintenance</html>' ),
			'nothing'    => array( '' ),
			'a number'   => array( '1' ),
			'empty'      => array( '{}' ),
		);
	}

	public function test_a_list_must_be_from_the_last_ten_minutes() {
		$now  = time();
		$code = function ( $generated_at ) use ( $now ) {
			$list = Keys::parse( $this->key_list( array( 'generated_at' => $generated_at ) ), $now );

			return is_wp_error( $list ) ? $list->get_error_code() : 'taken';
		};

		$this->assertSame( 'key_list_stale', $code( $now - 601 ) );
		$this->assertSame( 'taken', $code( $now - 600 ) );
		$this->assertSame( 'taken', $code( $now + 60 ), 'The clock of the vendor may be a minute fast.' );
		$this->assertSame( 'key_list_stale', $code( $now + 61 ) );
	}

	/**
	 * @dataProvider broken_copies
	 */
	public function test_a_broken_copy_of_the_list_is_fetched_again( $stored ) {
		$grant = $this->mint();
		AgentSite::write( $this->agent->storage()->option( 'keys' ), $stored );

		$this->assertNull( $this->agent->keys()->cached() );
		$this->assert_answered( $this->call( $grant ) );
		$this->assertSame( array( $this->key['id'] ), array_keys( $this->agent->keys()->cached()['keys'] ) );
	}

	public function broken_copies() {
		return array(
			'cut off'  => array( '{"generated_at":1,"keys":{' ),
			'no keys'  => array( '{"generated_at":1}' ),
			'no date'  => array( '{"keys":{}}' ),
			'not keys' => array( '{"generated_at":1,"keys":"all"}' ),
		);
	}

	public function test_the_list_is_asked_for_once_in_thirty_seconds() {
		$now  = time();
		$keys = $this->agent->keys();
		AgentSite::write( $this->agent->storage()->option( 'keyfetch' ), $now - 100 );

		$this->assertTrue( $keys->claim_refresh( $now ) );
		$this->assertFalse( $keys->claim_refresh( $now ) );
		$this->assertFalse( $keys->claim_refresh( $now + 29 ) );
		$this->assertTrue( $keys->claim_refresh( $now + 30 ) );
	}

	public function test_a_call_is_told_to_wait_only_while_another_can_still_be_fetching() {
		$now  = time();
		$gate = $this->agent->storage()->option( 'keyfetch' );
		$this->cache_keys( $this->key, 'active', $now - 700 );

		AgentSite::write( $gate, $now - 4 );
		$this->assertSame( 'busy', $this->agent->keys()->for_call( $now ) );

		AgentSite::write( $gate, $now - 5 );
		$this->assertSame( 'keys_unavailable', $this->agent->keys()->for_call( $now ) );
	}

	/**
	 * @dataProvider texts_in_base64url
	 */
	public function test_signatures_come_in_one_kind_of_base64( $bytes, $text ) {
		$this->assertSame( $bytes, Codec::b64url_decode( $text ) );
	}

	public function texts_in_base64url() {
		return array(
			'as it is'            => array( "\xfb\xff\xfe", '-__-' ),
			'one byte'            => array( 'a', 'YQ' ),
			'the other alphabet'  => array( null, '+//+' ),
			'filled up with ='    => array( null, 'YQ==' ),
			'a space'             => array( null, 'YW Jj' ),
			'a line end'          => array( null, "YWJj\n" ),
			'one letter too many' => array( null, 'YWJjY' ),
			'nothing'             => array( null, '' ),
		);
	}
}
