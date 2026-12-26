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
	 * Agent access ends first, also when the support user can't be removed yet. The support user is removed even
	 * when TrustedLogin can't be told. A failed request is retried later.
	 *
	 * @since 1.13.0
	 *
	 * @param string $identifier     Unique ID or "all".
	 * @param bool   $admin_recovery Share delivery with the admin page's other pending notifications.
	 * @param bool   $expiry_only    Preserve an extension that completes during automatic cleanup.
	 *
	 * @return bool|WP_Error True: access was removed, or "all" was passed and nobody has access. False: the identifier is empty or matches no support user. WP_Error: a support user was not removed.
	 */
	public function revoke( $identifier, $admin_recovery = false, $expiry_only = false ) {

		if ( empty( $identifier ) ) {
			$this->logging->log( 'Missing the revoke access identifier.', __METHOD__, 'error' );

			return false;
		}

		$agent_access = new AgentAccess( $this->config->ns() );
		if ( ! $expiry_only ) {
			$agent_access->end( $identifier );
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

		$secret_id = $this->get_revoke_id( $user->ID );
		if ( ! is_wp_error( $secret_id ) ) {
			$lock = RevokeLock::acquire( $this->config->ns(), $secret_id );
			if ( ! $lock ) {
				return new WP_Error( 'revoke_in_progress', __( 'Support access is being updated. Please try again.', 'trustedlogin' ) );
			}
		}

		if ( $expiry_only ) {
			wp_cache_delete( $user->ID, 'user_meta' );
			$renewed = (int) $this->support_user->get_expiration( $user ) > time();
			if ( $renewed ) {
				return false;
			}

			$agent_access->end( $identifier );
		}

		$added    = false;
		$retry_id = $this->revoke_at_saas( $secret_id, $admin_recovery, $added );

		// Integrations and older Clients may update expiry without acquiring the lock.
		if ( $expiry_only ) {
			wp_cache_delete( $user->ID, 'user_meta' );
			$extended = (int) $this->support_user->get_expiration( $user ) > time();
			if ( $extended ) {
				if ( $added ) {
					$queue = new RevokeQueue( $this->config->ns() );
					$queue->finish( $secret_id, 0, null );
				}
				return false;
			}
		}

		$notification_failed = false === $retry_id;
		if ( $retry_id ) {
			$cron                = new Cron( $this->config, $this->logging );
			$notification_failed = ! $cron->queue_saas_revoke_retry( $retry_id );
		}

		$user_id = $user->ID;
		$deleted = $this->support_user->delete( $identifier, true, true );
		unset( $lock );
		if ( $notification_failed ) {
			$this->report_notification_failure( $user_id );
		}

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
	 * @param string|WP_Error $secret_id Grant identifier or lookup error.
	 * @param bool            $admin_recovery Queue the notification for the admin fallback.
	 * @param bool            $added Whether this operation created a pending notice.
	 *
	 * @return string|false|null ID to retry, false on delivery and storage failure, null when handled.
	 */
	private function revoke_at_saas( $secret_id, $admin_recovery, &$added ) {

		$hash_failed = is_wp_error( $secret_id );
		if ( $hash_failed ) {
			$this->logging->log( sprintf( 'Could not generate the secret ID for the TrustedLogin revoke (%s): %s', $secret_id->get_error_code(), $secret_id->get_error_message() ), __METHOD__, 'error' );
			return false;
		}

		$cron        = new Cron( $this->config, $this->logging );
		$needs_https = ! $this->config->meets_ssl_requirement();
		$has_queue   = method_exists( $cron, 'queue_saas_revoke' );

		// A shared prefix can load an older Cron that only knows how to queue retries.
		if ( ! $has_queue && ( $needs_https || $admin_recovery ) ) {
			return $secret_id;
		}

		$cron_disabled = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$must_queue    = $admin_recovery || $needs_https;
		$can_defer     = $has_queue && ( $must_queue || ( ! $cron_disabled && ! Utils::doing_cron() ) );
		$queued        = $can_defer && $cron->queue_saas_revoke( $secret_id, $must_queue, $added );
		if ( $queued ) {
			return null;
		}

		// If storage fails, use the page's one attempt only if another integration hasn't taken it.
		$cannot_send = $needs_https || ( $admin_recovery && ! Cron::claim_admin_recovery_attempt() );
		if ( $cannot_send ) {
			return false;
		}

		$background = Utils::doing_cron() && ! $admin_recovery;
		$timeout    = $background ? null : self::FOREGROUND_TIMEOUT;
		$revoked    = $this->send_saas_revoke( $secret_id, $timeout );

		if ( ! is_wp_error( $revoked ) ) {
			return null;
		}

		$this->logging->log( 'SaaS revoke sync failed (' . $revoked->get_error_code() . ').', __METHOD__, 'error' );

		return $secret_id;
	}

	/**
	 * Report delivery failure independently of the local removal result.
	 *
	 * @param int $user_id Local support user.
	 */
	private function report_notification_failure( $user_id ) {
		$this->logging->log( 'Could not save or send the revoke notification.', __METHOD__, 'error' );
		/**
		 * Fires when TrustedLogin could not be notified and no retry could be saved.
		 *
		 * @since 1.13.0
		 * @param int $user_id Local support user.
		 */
		do_action( 'trustedlogin/' . $this->config->ns() . '/revoke_notification_failed', $user_id );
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
