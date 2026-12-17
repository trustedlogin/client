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
	 * @param string $identifier Unique ID or "all".
	 *
	 * @return bool|WP_Error True: access was removed, or "all" was passed and nobody has access. False: the identifier is empty or matches no support user. WP_Error: a support user was not removed.
	 */
	public function revoke( $identifier ) {

		if ( empty( $identifier ) ) {
			$this->logging->log( 'Missing the revoke access identifier.', __METHOD__, 'error' );

			return false;
		}

		if ( 'all' === $identifier ) {
			$result = true;

			foreach ( $this->support_user->get_all() as $user ) {
				$revoked = $this->revoke( $this->support_user->get_user_identifier( $user ) );

				if ( is_wp_error( $revoked ) ) {
					$result = $revoked;
				}
			}

			return $result;
		}

		if ( null === $this->support_user->get( $identifier ) ) {
			$this->logging->log( 'User does not exist; access may have already been revoked.', __METHOD__, 'error' );

			return false;
		}

		$this->revoke_at_saas( $identifier );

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
	 * Queues the notification to TrustedLogin, or sends it directly when cron is unavailable or already running.
	 *
	 * @since 1.13.0
	 *
	 * @param string $identifier Unique ID of the support user.
	 *
	 * @return void
	 */
	private function revoke_at_saas( $identifier ) {

		$secret_id = $this->support_user->get_secret_id( $identifier );

		$missing_user = null === $secret_id;
		if ( $missing_user ) {
			$this->logging->log( 'Could not notify TrustedLogin of the revoke because the support user no longer exists.', __METHOD__, 'error' );
			return;
		}

		$hash_failed = is_wp_error( $secret_id );
		if ( $hash_failed ) {
			$this->logging->log( sprintf( 'Could not generate the secret ID for the TrustedLogin revoke (%s): %s', $secret_id->get_error_code(), $secret_id->get_error_message() ), __METHOD__, 'error' );
			return;
		}

		$cron      = new Cron( $this->config, $this->logging );
		$can_defer = ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! Utils::doing_cron();
		if ( $can_defer && $cron->queue_saas_revoke( $secret_id ) ) {
			return;
		}

		$revoked = $this->send_saas_revoke( $secret_id );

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
	 * @param string $secret_id Site secret identifier.
	 *
	 * @return true|WP_Error
	 */
	public function send_saas_revoke( $secret_id ) {

		$site_access = new SiteAccess( $this->config, $this->logging );

		return $site_access->revoke( $secret_id, new Remote( $this->config, $this->logging ) );
	}
}
