<?php
/**
 * Hands a sealed grant to the vendor.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Delivers the grant payload to the vendor's Connector.
 */
interface Delivery {

	/**
	 * Delivers a grant.
	 *
	 * @param string $ns     Namespace.
	 * @param string $sealed Sealed payload, raw bytes.
	 *
	 * @return true|\WP_Error
	 */
	public function deliver( string $ns, string $sealed );
}
