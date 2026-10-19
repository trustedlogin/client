<?php
/**
 * Delivery for environments without a delivery service.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Always refuses.
 */
final class UnavailableDelivery implements Delivery {

	/**
	 * Refuses.
	 *
	 * @param string $ns     Namespace.
	 * @param string $sealed Sealed payload.
	 *
	 * @return \WP_Error
	 */
	public function deliver( string $ns, string $sealed ) {
		return new \WP_Error( 'delivery_unavailable', __( 'Delivery unavailable: this site cannot send agent access to the vendor yet.', 'trustedlogin' ) );
	}
}
