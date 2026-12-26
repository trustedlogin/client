<?php
/**
 * Signed access request links.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Checks a link made by the vendor's Connector. The link never supplies a
 * key or where to fetch one; `vendor_website` is shown and never used.
 */
final class Link {

	const MAX_LIFETIME = DAY_IN_SECONDS;

	/**
	 * Verifies a link.
	 *
	 * @param Agent  $agent Module.
	 * @param string $req   `tl_req` value.
	 * @param string $sig   `tl_sig` value.
	 * @param array  $key_list  Fresh key list.
	 * @param int    $now   Time.
	 *
	 * @return array|WP_Error Payload plus `key_pub`.
	 */
	public static function verify( Agent $agent, string $req, string $sig, array $key_list, int $now ) {
		$invalid = new WP_Error( 'link_invalid', __( 'This access request link is not valid. Ask the support team for a new one.', 'trustedlogin' ) );

		$payload_json = Codec::b64url_decode( $req );
		$signature    = Codec::b64url_decode( $sig );

		if ( null === $payload_json || null === $signature || SODIUM_CRYPTO_SIGN_BYTES !== strlen( $signature ) ) {
			return $invalid;
		}

		$payload = json_decode( $payload_json, true );

		if ( ! is_array( $payload ) || ! isset( $payload['key_id'] ) || ! Codec::is_hex( $payload['key_id'], 16 ) ) {
			return $invalid;
		}

		$key = $key_list['keys'][ $payload['key_id'] ] ?? null;

		if ( ! $key || 'active' !== $key['status'] ) {
			return $invalid;
		}

		$key_pub = (string) $key['public_key'];

		if ( ! sodium_crypto_sign_verify_detached( $signature, "TL-AGENT-LINK-1\n" . $req, (string) hex2bin( $key_pub ) ) ) {
			return $invalid;
		}

		$required = array( 'actor_type', 'audience', 'duration_minutes', 'expires_at', 'ns', 'operations', 'reason', 'reference', 'request_id', 'run_ref', 'v' );
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $payload ) ) {
				return $invalid;
			}
		}

		if ( 1 !== $payload['v'] || ! Codec::is_hex( $payload['request_id'], 32 ) || ! Codec::is_hex( $payload['run_ref'], 32 )
			|| ! in_array( $payload['actor_type'], array( 'bot', 'staff', 'any' ), true )
			|| ! is_int( $payload['duration_minutes'] ) || ! is_int( $payload['expires_at'] )
			|| ! is_array( $payload['operations'] ) || array() === $payload['operations'] || ! Codec::is_list( $payload['operations'] )
			|| ! is_string( $payload['reason'] ) || ! is_string( $payload['reference'] ) || ! is_string( $payload['audience'] )
		) {
			return $invalid;
		}

		if ( $payload['ns'] !== $agent->ns() ) {
			return $invalid;
		}

		$audience = Codec::site_audience();

		if ( $payload['audience'] !== $audience ) {
			return new WP_Error(
				'link_audience',
				sprintf(
					/* translators: %s: the site address the link was made for. */
					__( 'This access request was made for a different site: %s. Open it on that site.', 'trustedlogin' ),
					esc_html( $payload['audience'] )
				)
			);
		}

		if ( $payload['expires_at'] <= $now ) {
			return new WP_Error( 'link_expired', __( 'This access request link has expired. Ask the support team for a new one.', 'trustedlogin' ) );
		}

		if ( $payload['expires_at'] > $now + self::MAX_LIFETIME + Keys::CLOCK_TOLERANCE ) {
			return $invalid;
		}

		$registry = $agent->registry();
		foreach ( $payload['operations'] as $name ) {
			if ( ! is_string( $name ) || ! $registry->get( $name ) ) {
				return new WP_Error( 'link_operation', __( 'This access request asks for an action this site does not offer. Ask the support team for a new link.', 'trustedlogin' ) );
			}
		}

		if ( $agent->grants()->request_used( $payload['request_id'] ) ) {
			return new WP_Error( 'request_used', __( 'This access request has already been used on this site.', 'trustedlogin' ) );
		}

		$payload['key_pub'] = $key_pub;

		return $payload;
	}
}
