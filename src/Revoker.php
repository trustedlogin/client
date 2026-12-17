<?php
/**
 * Class Revoker
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2026 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Removes the support user locally and arranges for TrustedLogin to revoke the grant.
 *
 * Needs no {@see Client}, so access also ends when TrustedLogin is turned off by a constant or the
 * site doesn't meet the encryption requirements.
 *
 * @since 1.13.0
 */
final class Revoker {

	/**
	 * HTTP timeout in seconds for a revoke that blocks a page load.
	 *
	 * @since 1.13.0
	 */
	const FOREGROUND_TIMEOUT = 3;

	/**
	 * Config instance.
	 *
	 * @since 1.13.0
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Logging instance.
	 *
	 * @since 1.13.0
	 *
	 * @var Logging
	 */
	private $logging;

	/**
	 * SupportUser instance.
	 *
	 * @since 1.13.0
	 *
	 * @var SupportUser
	 */
	private $support_user;

	/**
	 * Revoker constructor.
	 *
	 * @since 1.13.0
	 *
	 * @param Config  $config  Config instance.
	 * @param Logging $logging Logging instance.
	 */
	public function __construct( Config $config, Logging $logging ) {
		$this->config       = $config;
		$this->logging      = $logging;
		$this->support_user = new SupportUser( $config, $logging );
	}

	/**
	 * Revokes one support user's access, or everyone's.
	 *
	 * The support user is removed even when TrustedLogin can't be told. A failed request is retried later.
	 *
	 * @since 1.13.0
	 *
	 * @param string $identifier     Unique ID or "all".
	 * @param bool   $admin_recovery Share delivery with the admin page's other pending notifications.
	 *
	 * @return bool|WP_Error True: access was removed, or "all" was passed and nobody has access. False: the identifier is empty or matches no support user. WP_Error: a support user was not removed.
	 */
	public function revoke( $identifier, $admin_recovery = false ) {

		if ( empty( $identifier ) ) {
			$this->logging->log( 'Missing the revoke access identifier.', __METHOD__, 'error' );

			return false;
		}

		if ( 'all' === $identifier ) {
			$result = true;

			foreach ( $this->support_user->get_all() as $user ) {
				$user_identifier = $this->support_user->get_user_identifier( $user );
				$valid           = is_string( $user_identifier ) && '' !== $user_identifier && 'all' !== $user_identifier;
				if ( ! $valid ) {
					if ( $user && SupportUserQuery::is_on_site( $user->ID ) ) {
						$result = new WP_Error( 'support_user_not_deleted', esc_html__( 'The support user was not deleted.', 'trustedlogin' ) );
					}
					continue;
				}

				$revoked = $this->revoke( $user_identifier, $admin_recovery );

				if ( is_wp_error( $revoked ) ) {
					$result = $revoked;
				}
			}

			return $result;
		}

		$user = $this->support_user->get( $identifier );
		if ( ! $user ) {
			$this->logging->log( 'User does not exist; access may have already been revoked.', __METHOD__, 'error' );

			return false;
		}

		$this->revoke_at_saas( $user->ID, $admin_recovery );

		$deleted = $this->support_user->delete( $identifier, true, true );

		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		/**
		 * Local cleanup succeeded. TrustedLogin may still be processing the revoke.
		 *
		 * @since 1.0.0
		 */
		do_action(
			'trustedlogin/' . $this->config->ns() . '/access/revoked',
			array(
				'url'    => get_site_url(),
				'ns'     => $this->config->ns(),
				'action' => 'revoked',
			)
		);

		return true;
	}

	/**
	 * Returns the ID accepted by TrustedLogin, or derives it for an older grant.
	 * A copy of the site at another URL must not revoke the original site's grant.
	 *
	 * @since 1.13.0
	 *
	 * @param int $user_id Support user on this site.
	 *
	 * @return string|WP_Error
	 */
	public function get_revoke_id( $user_id ) {
		$stored = get_user_option( 'tl_' . $this->config->ns() . '_revoke_id', $user_id );
		$valid  = is_array( $stored ) && isset( $stored['site'], $stored['id'] ) && get_site_url() === $stored['site']
			&& is_string( $stored['id'] ) && preg_match( '/^[a-f0-9]{32}$/D', $stored['id'] );
		if ( $valid ) {
			return $stored['id'];
		}

		$site_hash = $this->support_user->get_site_hash( $user_id );
		$has_hash  = is_string( $site_hash ) && '' !== $site_hash;
		if ( ! $has_hash ) {
			return new WP_Error( 'missing_site_hash', 'Missing site hash for the support user.' );
		}

		$endpoint = new Endpoint( $this->config, $this->logging );
		return $endpoint->generate_secret_id( $site_hash );
	}

	/**
	 * Sends the notification during the request unless the integration opts into background delivery.
	 *
	 * @since 1.13.0
	 *
	 * @param int  $user_id        Support user on this site.
	 * @param bool $admin_recovery Queue the notification for the admin fallback.
	 *
	 * @return void
	 */
	private function revoke_at_saas( $user_id, $admin_recovery ) {

		$secret_id   = $this->get_revoke_id( $user_id );
		$hash_failed = is_wp_error( $secret_id );
		if ( $hash_failed ) {
			$this->logging->log( sprintf( 'Could not generate the secret ID for the TrustedLogin revoke (%s): %s', $secret_id->get_error_code(), $secret_id->get_error_message() ), __METHOD__, 'error' );
			return;
		}

		$cron          = new Cron( $this->config, $this->logging );
		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$can_defer     = $admin_recovery || ( ! $cron_disabled && ! Utils::doing_cron() );
		$queued        = $can_defer && $cron->queue_saas_revoke( $secret_id, $admin_recovery );
		if ( $queued ) {
			return;
		}

		// A direct send here would bypass the shared limit for the admin page.
		if ( $admin_recovery ) {
			$this->logging->log( 'Could not save the admin recovery notification.', __METHOD__, 'error' );
			return;
		}

		$revoked = $this->send_saas_revoke( $secret_id, self::FOREGROUND_TIMEOUT );

		if ( ! is_wp_error( $revoked ) ) {
			return;
		}

		$this->logging->log( 'SaaS revoke sync failed (' . $revoked->get_error_code() . '). Queueing retry; local revoke will continue.', __METHOD__, 'error' );

		$cron->queue_saas_revoke_retry( $secret_id );
	}

	/**
	 * Sends the revoke request for one secret ID.
	 *
	 * @since 1.13.0
	 *
	 * @param string   $secret_id Site secret identifier.
	 * @param int|null $timeout   HTTP timeout in seconds, or null for the default.
	 *
	 * @return true|WP_Error
	 */
	public function send_saas_revoke( $secret_id, $timeout = null ) {

		$site_access = new SiteAccess( $this->config, $this->logging );

		return $site_access->revoke( $secret_id, new Remote( $this->config, $this->logging ), $timeout );
	}
}
