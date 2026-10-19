<?php
/**
 * Posts the sealed grant straight to the vendor's Connector.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Client;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Used only on local and development environments.
 */
final class LocalDelivery implements Delivery {

	/**
	 * Vendor website.
	 *
	 * @var string
	 */
	private $website;

	/**
	 * Constructor.
	 *
	 * @param string $website Vendor website.
	 */
	public function __construct( string $website ) {
		$this->website = $website;
	}

	/**
	 * Delivers a grant.
	 *
	 * @param string $ns     Namespace.
	 * @param string $sealed Sealed payload.
	 *
	 * @return true|WP_Error
	 */
	public function deliver( string $ns, string $sealed ) {
		$url = add_query_arg( array( 'rest_route' => '/trustedlogin/v1/agent/grants' ), trailingslashit( $this->website ) );

		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout'     => 10,
				'redirection' => 0,
				'user-agent'  => 'TrustedLogin-SDK/' . Client::VERSION,
				'headers'     => array( 'Content-Type' => 'application/json' ),
				'body'        => wp_json_encode(
					array(
						'ns'     => $ns,
						'sealed' => Codec::b64url_encode( $sealed ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'delivery_failed', sprintf( 'The vendor did not accept the grant (HTTP %d).', $code ) );
		}

		return true;
	}
}
