<?php
/**
 * Keeps the sealed grants of request links that a site would send to the vendor.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Tests\Helpers;

use TrustedLogin\Agent\Delivery;

final class AgentDelivery implements Delivery {

	/**
	 * Deliveries: `ns` and `sealed`.
	 *
	 * @var array[]
	 */
	public $sent = array();

	/**
	 * What a delivery answers instead of success.
	 *
	 * @var \WP_Error|null
	 */
	public $failure;

	public function deliver( string $ns, string $sealed ) {
		$this->sent[] = array(
			'ns'     => $ns,
			'sealed' => $sealed,
		);

		return $this->failure ? $this->failure : true;
	}
}
