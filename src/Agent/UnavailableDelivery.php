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
		return new \WP_Error( 'delivery_unavailable', __( 'A link that asks for AI agent access cannot be used on this site yet. Nothing was changed. You can allow an AI agent in the form on this page instead.', 'trustedlogin' ) );
	}
}
