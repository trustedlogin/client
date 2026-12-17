<?php
/**
 * Creates support users without a grant.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Tests\Helpers;

trait SupportUserFixtureTrait {

	/**
	 * Creates a support user for a namespace on the current site.
	 *
	 * @param string   $ns         Namespace.
	 * @param int|null $expires    Expiration timestamp, or null to write none.
	 * @param string   $registered Value for user_registered.
	 *
	 * @return array{0: int, 1: string} User ID and identifier hash.
	 */
	private function seed_support_user( $ns, $expires, $registered = '2020-01-01 00:00:00' ) {
		$user_id    = self::factory()->user->create(
			array(
				'role'            => 'editor',
				'user_registered' => $registered,
			)
		);
		$identifier = md5( wp_generate_uuid4() );

		update_user_option( $user_id, 'tl_' . $ns . '_id', $identifier, true );
		update_user_option( $user_id, 'tl_' . $ns . '_site_hash', str_repeat( 'b', 32 ), true );

		if ( ! is_null( $expires ) ) {
			update_user_option( $user_id, 'tl_' . $ns . '_expires', $expires );
		}

		return array( $user_id, $identifier );
	}
}
