<?php
/**
 * What a site with agent access sends to others, and when.
 *
 * Vendors tell their customers in the readme of their plugin, with the text in docs/external-services.md. When a test
 * here fails, correct that text too.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Client;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * @group agent
 */
class TrustedLoginAgentRequestsTest extends AgentTestCase {

	/**
	 * These tests start before the first agent grant.
	 *
	 * @var bool
	 */
	protected $has_tables = false;

	/**
	 * The requests the site sent since the last time, in order.
	 *
	 * @return string[] Method, host and path of each, and the fields of its body.
	 */
	private function sent() {
		$sent = array();

		foreach ( AgentSite::$requests as $request ) {
			$query  = array();
			$fields = json_decode( (string) $request['args']['body'], true );
			wp_parse_str( (string) wp_parse_url( $request['url'], PHP_URL_QUERY ), $query );

			$path   = isset( $query['rest_route'] ) ? $query['rest_route'] : wp_parse_url( $request['url'], PHP_URL_PATH );
			$path   = preg_replace( '#/sites/\w{16,}#', '/sites/{id}', $path );
			$sent[] = trim( $request['args']['method'] . ' ' . wp_parse_url( $request['url'], PHP_URL_HOST ) . $path . ' ' . implode( ', ', array_keys( (array) $fields ) ) );
		}

		AgentSite::$requests = array();

		return $sent;
	}

	public function test_opening_the_page_asks_the_vendor_for_its_keys_and_tells_trustedlogin_nothing() {
		AgentSite::property( AgentSite::property( $this->client, 'admin' ), 'form' )->get_auth_screen();

		$agents = array_combine( wp_list_pluck( AgentSite::$requests, 'url' ), wp_list_pluck( wp_list_pluck( AgentSite::$requests, 'args' ), 'user-agent' ) );

		$this->assertSame(
			array(
				'GET tl-vendor.test/trustedlogin/v1/public_key',
				'POST tl-customer.test' . AgentSite::ROUTE,
				'GET tl-vendor.test/trustedlogin/v1/signature_keys',
			),
			$this->sent()
		);

		foreach ( $agents as $url => $user_agent ) {
			if ( false !== strpos( $url, 'public_key' ) ) {
				$this->assertStringContainsString( AgentSite::HOME, $user_agent, 'WordPress puts the site address in the name it gives itself.' );
			} elseif ( false !== strpos( $url, 'signature_keys' ) ) {
				$this->assertSame( 'TrustedLogin-SDK/' . Client::VERSION, $user_agent );
			}
		}
	}

	public function test_granting_access_sends_only_the_listed_fields() {
		$grant = $this->grant_with_agent();

		$this->assertSame(
			array(
				'GET tl-vendor.test/trustedlogin/v1/public_key',
				'GET tl-vendor.test/trustedlogin/v1/signature_keys',
				'POST app.trustedlogin.com/api/v1/sites secretId, identifier, siteUrl, publicKey, accessKey, wpUserId, expiresAt, version, nonce, clientPublicKey, metaData',
			),
			$this->sent()
		);

		$envelope = end( AgentSite::$envelopes );

		$this->assertSame( hash( 'sha256', 'local-test' ), $envelope['accessKey'], 'The license key leaves the site only as a hash.' );
		$this->assertSame( array( 'tl_agent' ), array_keys( $envelope['metaData'] ) );
		$this->assertStringNotContainsString( $grant['id'], wp_json_encode( $envelope ), 'Only the vendor can read the agent access.' );
	}

	public function test_a_run_and_the_end_of_access_send_only_the_listed_fields() {
		$grant = $this->grant_with_agent();
		$this->sent();

		$this->assert_answered( $this->call( array_merge( $grant, array( 'run_ref' => 'run-1' ) ) ) );
		$this->assert_answered( $this->call( array_merge( $grant, array( 'run_ref' => 'run-1' ) ) ) );
		$this->assertSame( array( 'POST app.trustedlogin.com/api/v1/sites/{id}/verify-identifier timestamp, user_agent, user_ip, site_url, kind, run' ), $this->sent(), 'Once for each run.' );

		$this->cache_keys( $this->key, 'active', time() - 9 * MINUTE_IN_SECONDS );
		$this->assert_answered( $this->call( array_merge( $grant, array( 'run_ref' => 'run-1' ) ) ) );
		$this->assertSame( array( 'GET tl-vendor.test/trustedlogin/v1/signature_keys' ), $this->sent() );

		$this->client->revoke_access( 'all' );
		$this->assertSame( array( 'DELETE app.trustedlogin.com/api/v1/sites/{id}' ), $this->sent() );
	}
}
