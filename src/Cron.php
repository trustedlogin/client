<?php
/**
 * Class Cron
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Cron
 *
 * @since 1.0.0
 */
final class Cron {

	/**
	 * Maximum number of times the SaaS-revoke retry cron will reattempt a
	 * single secret_id before giving up. Each attempt waits longer than
	 * the previous (5 min × attempt, capped at 1 hour).
	 *
	 * @since 1.10.0
	 */
	const MAX_SAAS_REVOKE_RETRIES = 5;

	/**
	 * Core cron hook the expired-access sweep runs on.
	 *
	 * @since 1.11.0
	 */
	const RECONCILE_HOOK = 'wp_privacy_delete_old_export_files';

	/**
	 * Transient, formatted with the namespace, that limits the `admin_init`
	 * sweep to once an hour.
	 *
	 * @since 1.11.0
	 */
	const RECONCILE_FALLBACK_TRANSIENT = 'tl_%s_reconcile_ran';

	/**
	 * Transient, formatted with the namespace, holding the support users the
	 * sweep failed to revoke: identifier => array( failures, retry_after ).
	 *
	 * @since 1.11.0
	 */
	const RECONCILE_FAILURES_TRANSIENT = 'tl_%s_reconcile_failures';

	/**
	 * Longest wait, in seconds, before the sweep retries a support user it
	 * failed to revoke. The wait doubles from two hours with each failure.
	 *
	 * @since 1.11.0
	 */
	const RECONCILE_MAX_BACKOFF = DAY_IN_SECONDS;

	/**
	 * Lock assigned to the cron loopback started by this page.
	 *
	 * @since 1.13.0
	 * @var string
	 */
	private static $spawned_lock = '';

	/**
	 * Config instance.
	 *
	 * @since 1.0.0
	 *
	 * @var \TrustedLogin\Config
	 */
	private $config;

	/**
	 * The hook name for the cron job.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	private $hook_name;

	/**
	 * The hook name for the deferred SaaS-revoke retry job.
	 *
	 * @since 1.10.0
	 *
	 * @var string
	 */
	private $retry_hook_name;

	/**
	 * Pending notifications for the current site.
	 *
	 * @var RevokeQueue
	 * @since 1.13.0
	 */
	private $queue;

	/**
	 * Logging instance.
	 *
	 * @since 1.0.0
	 *
	 * @var null|\TrustedLogin\Logging $logging
	 */
	private $logging;

	/**
	 * Cron constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Config  $config Config instance.
	 * @param Logging $logging Logging instance.
	 */
	public function __construct( Config $config, Logging $logging ) {
		$this->config  = $config;
		$this->logging = $logging;
		$this->queue   = new RevokeQueue( $config->ns() );

		$this->hook_name       = 'trustedlogin/' . $this->config->ns() . '/access/revoke';
		$this->retry_hook_name = 'trustedlogin/' . $this->config->ns() . '/site/retry_revoke';
	}

	/**
	 * Add hooks that end support access when it expires.
	 *
	 * The cron job is scheduled by {@see schedule()} and revoked by {@see revoke()}.
	 *
	 * @since 1.0.0
	 */
	public function init() {
		add_action( $this->hook_name, array( $this, 'revoke' ), 1, 2 );
		add_filter( 'cron_request', array( $this, 'remember_cron_request' ) );
		add_action( $this->retry_hook_name, array( $this, 'retry_saas_revoke' ), 1 );

		// Core's only hourly event, re-created on every `init`.
		add_action( self::RECONCILE_HOOK, array( $this, 'reconcile' ), 1 );
		add_action( self::RECONCILE_HOOK, array( $this, 'maintain_agent_access' ), 2 );

		// Covers sites where a plugin that turns off privacy tools has unscheduled that event.
		add_action( 'admin_init', array( $this, 'maybe_reconcile_without_core_event' ) );

		// Ends access on time when the events above run late, also for application passwords.
		add_filter( 'determine_current_user', array( $this, 'log_out_expired_user' ), PHP_INT_MAX );

		// The vendor's plugin, or another one, can load after WordPress has looked up the current user.
		if ( did_action( 'set_current_user' ) && is_user_logged_in() && ! $this->log_out_expired_user( get_current_user_id() ) ) {
			wp_set_current_user( 0 );
		}
	}

	/**
	 * Treats a support user whose access has expired as logged out, and revokes the access later in the same request.
	 *
	 * Reads only user meta that WordPress has already loaded to check the login cookie.
	 *
	 * @since 1.13.0
	 *
	 * @param int|false $user_id The user WordPress found for this request.
	 *
	 * @return int|false False for a support user whose access has expired. Otherwise, the value passed in.
	 */
	public function log_out_expired_user( $user_id ) {

		if ( ! $user_id ) {
			return $user_id;
		}

		$query = new SupportUserQuery( $this->config, $this->logging );

		if ( ! $query->has_expired( $user_id ) ) {
			return $user_id;
		}

		// Deleting a user needs post types, which are registered on `init`.
		$hook_name = did_action( 'wp_loaded' ) ? 'shutdown' : 'wp_loaded';

		add_action( $hook_name, array( $this, 'reconcile' ) );

		return false;
	}

	/**
	 * Revokes support users whose access has expired. Backstops
	 * {@see Cron::revoke()}: WordPress consumes that event without running
	 * it while the plugin is inactive.
	 *
	 * @since 1.11.0
	 *
	 * @param bool $admin_recovery Queue the sweep's notifications for the admin page's shared allowance.
	 *
	 * @return void
	 */
	public function reconcile( $admin_recovery = false ) {

		try {
			$this->revoke_expired( $admin_recovery );

			// WordPress can consume a one-off event while the integration is inactive.
			$recover = ! $admin_recovery && Utils::doing_cron();
			if ( $recover ) {
				foreach ( array( 'initial', '' ) as $batch ) {
					$args = $batch ? array( $batch ) : array();
					$next = wp_next_scheduled( $this->retry_hook_name, $args );
					if ( ! $next ) {
						$this->retry_saas_revoke( $batch );
					}
				}
			}
		} catch ( \Exception $exception ) {
			$this->logging->log( 'The expired-access sweep failed: ' . $exception->getMessage(), __METHOD__, 'error' );
		} catch ( \Error $error ) {
			$this->logging->log( 'The expired-access sweep failed: ' . $error->getMessage(), __METHOD__, 'error' );
		}
	}

	/**
	 * Hooked Action: ends agent access whose support user is gone, and deletes old call logs.
	 *
	 * Runs while the site has agent tables, also after the vendor or the site turned agent access off.
	 *
	 * @since 1.13.0
	 *
	 * @return void
	 */
	public function maintain_agent_access() {
		$agent_access = new AgentAccess( $this->config->ns() );
		$agent_access->maintain( $this->config, $this->logging );
	}

	/**
	 * Runs the sweep at most once an hour per namespace when core's hourly
	 * event is missing or more than an hour overdue, as on a site with
	 * `DISABLE_WP_CRON` and no system cron. Runs only for a logged-in user
	 * who can manage options, and never during an Ajax request.
	 *
	 * @since 1.11.0
	 *
	 * @return void
	 */
	public function maybe_reconcile_without_core_event() {

		if ( Utils::doing_ajax() ) {
			return;
		}

		$can_run = is_user_logged_in() && current_user_can( 'manage_options' );

		if ( ! $can_run ) {
			return;
		}

		$next_run    = wp_next_scheduled( self::RECONCILE_HOOK );
		$is_on_track = $next_run && $next_run > time() - HOUR_IN_SECONDS;

		if ( ! $is_on_track ) {
			$transient = sprintf( self::RECONCILE_FALLBACK_TRANSIENT, $this->config->ns() );
			$ran       = Utils::get_transient( $transient );
			if ( ! $ran ) {
				Utils::set_transient( $transient, time(), HOUR_IN_SECONDS );
				$this->reconcile( true );
				$this->maintain_agent_access();
			}
		}

		// The marker is autoloaded only while work remains. Older queues still have their retry timer.
		if ( $is_on_track ) {
			$pending_work = $this->queue->has_work()
				|| wp_next_scheduled( $this->retry_hook_name )
				|| wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) );
			if ( ! $pending_work ) {
				return;
			}
		}

		// An integration loaded only in admin can miss its event even when core cron runs.
		$pending = $this->queue->read();
		if ( empty( $pending ) ) {
			return;
		}

		// Prefer a first notification and leave the other batch's timer alone.
		$cutoff      = $is_on_track ? time() - HOUR_IN_SECONDS : time();
		$initial_due = in_array( 0, $pending, true ) && $this->is_revoke_due( array( 'initial' ), $cutoff );
		$retry_due   = ! $initial_due && max( $pending ) > 0 && $this->is_revoke_due( array(), $cutoff );
		if ( ! $initial_due && ! $retry_due ) {
			return;
		}

		$can_send = $this->config->meets_ssl_requirement() && self::claim_admin_recovery_attempt();
		if ( ! $can_send ) {
			return;
		}

		wp_clear_scheduled_hook( $this->retry_hook_name, $initial_due ? array( 'initial' ) : array() );
		$this->send_pending_revokes( $initial_due, true );
	}

	/**
	 * WordPress sets the lock before trying its loopback. The request can fail to start.
	 *
	 * @since 1.13.0
	 *
	 * @param array $request Loopback request with its lock key.
	 *
	 * @return array
	 */
	public function remember_cron_request( $request ) {
		if ( isset( $request['key'] ) ) {
			self::$spawned_lock = (string) $request['key'];
		}
		return $request;
	}

	/**
	 * Reserve one HTTP attempt across vendor-prefixed SDKs, including when the queue cannot be saved.
	 *
	 * @internal
	 * @since 1.13.0
	 *
	 * @return bool Whether this admin request can send a notification.
	 */
	public static function claim_admin_recovery_attempt() {
		if ( ! empty( $GLOBALS['trustedlogin_admin_recovery_attempted'] ) ) {
			return false;
		}

		// WordPress removes the event just before running its callback.
		$lock             = (string) get_transient( 'doing_cron' );
		$has_lock_timeout = defined( 'WP_CRON_LOCK_TIMEOUT' );
		$timeout          = $has_lock_timeout ? (int) constant( 'WP_CRON_LOCK_TIMEOUT' ) : MINUTE_IN_SECONDS;
		$busy             = $lock && $lock !== self::$spawned_lock && (float) $lock + $timeout > microtime( true );
		if ( $busy ) {
			return false;
		}

		$GLOBALS['trustedlogin_admin_recovery_attempted'] = true;
		return true;
	}

	/**
	 * A missing event can mean WordPress ran it while the plugin was inactive.
	 *
	 * @since 1.13.0
	 *
	 * @param array $args   Cron arguments for the batch.
	 * @param int   $cutoff Latest timestamp eligible for recovery.
	 *
	 * @return bool
	 */
	private function is_revoke_due( array $args, $cutoff ) {
		$next = wp_next_scheduled( $this->retry_hook_name, $args );
		return ! $next || $next <= $cutoff;
	}

	/**
	 * Revokes each expired support user through {@see Revoker::revoke()},
	 * which notifies TrustedLogin and fires `access/revoked`. Each user is
	 * checked again just before its revoke, so access extended while the
	 * sweep runs is kept. A user whose revoke fails is retried after a
	 * growing wait, and does not stop the others.
	 *
	 * @since 1.11.0
	 *
	 * @param bool $admin_recovery Whether this is an admin page's fallback sweep.
	 *
	 * @return void
	 */
	private function revoke_expired( $admin_recovery ) {

		$support_user = new SupportUser( $this->config, $this->logging );
		$identifiers  = $support_user->get_expired_identifiers();

		if ( empty( $identifiers ) ) {
			return;
		}

		$revoker  = new Revoker( $this->config, $this->logging );
		$failures = $this->get_reconcile_failures();
		$changed  = false;

		foreach ( $identifiers as $identifier ) {
			$is_backing_off = isset( $failures[ $identifier ] ) && $failures[ $identifier ]['retry_after'] > time();

			if ( $is_backing_off ) {
				continue;
			}

			$user = $support_user->get( $identifier );

			if ( null === $user || $support_user->is_active( $user ) ) {
				continue;
			}

			$this->logging->log( 'Access has expired; revoking.', __METHOD__, 'notice' );

			$error = null;

			try {
				$revoked = $revoker->revoke( $identifier, $admin_recovery, true );

				if ( is_wp_error( $revoked ) ) {
					$error = $revoked->get_error_message();
				}
			} catch ( \Exception $exception ) {
				$error = $exception->getMessage();
			} catch ( \Error $exception ) {
				$error = $exception->getMessage();
			}

			if ( null === $error ) {
				if ( isset( $failures[ $identifier ] ) ) {
					unset( $failures[ $identifier ] );
					$changed = true;
				}

				continue;
			}

			$failure_count = isset( $failures[ $identifier ] ) ? $failures[ $identifier ]['count'] + 1 : 1;
			$backoff       = (int) min( 2 * HOUR_IN_SECONDS * pow( 2, $failure_count - 1 ), self::RECONCILE_MAX_BACKOFF );

			$failures[ $identifier ] = array(
				'count'       => $failure_count,
				'retry_after' => time() + $backoff,
			);
			$changed                 = true;

			$this->logging->log( sprintf( 'Revoking expired access failed (attempt %d); retrying in %d seconds: %s', $failure_count, $backoff, $error ), __METHOD__, 'error' );
		}

		if ( $changed ) {
			$this->save_reconcile_failures( $failures );
		}
	}

	/**
	 * Returns the sweep's failed revokes, keyed by identifier.
	 *
	 * @since 1.11.0
	 *
	 * @return array<string, array{count: int, retry_after: int}>
	 */
	private function get_reconcile_failures() {

		$stored   = Utils::get_transient( sprintf( self::RECONCILE_FAILURES_TRANSIENT, $this->config->ns() ) );
		$failures = array();

		if ( ! is_array( $stored ) ) {
			return $failures;
		}

		foreach ( $stored as $identifier => $failure ) {
			if ( ! is_array( $failure ) || ! isset( $failure['count'], $failure['retry_after'] ) ) {
				continue;
			}

			$failures[ (string) $identifier ] = array(
				'count'       => (int) $failure['count'],
				'retry_after' => (int) $failure['retry_after'],
			);
		}

		return $failures;
	}

	/**
	 * Stores the sweep's failed revokes, or deletes the row when none remain.
	 *
	 * @since 1.11.0
	 *
	 * @param array<string, array{count: int, retry_after: int}> $failures Failed revokes, keyed by identifier.
	 *
	 * @return void
	 */
	private function save_reconcile_failures( array $failures ) {

		$transient = sprintf( self::RECONCILE_FAILURES_TRANSIENT, $this->config->ns() );

		if ( empty( $failures ) ) {
			Utils::delete_transient( $transient );

			return;
		}

		Utils::set_transient( $transient, $failures, 2 * self::RECONCILE_MAX_BACKOFF );
	}

	/**
	 * Compute the retry delay (in seconds) for a given attempt count.
	 * Linear backoff capped at 1 hour: 5, 10, 15, 20, 25 minutes →
	 * after MAX attempts the queue gives up.
	 *
	 * @since 1.10.0
	 *
	 * @param int $attempt 1-indexed.
	 */
	private function retry_backoff_seconds( $attempt ) {
		return (int) min( 5 * MINUTE_IN_SECONDS * max( 1, (int) $attempt ), HOUR_IN_SECONDS );
	}

	/**
	 * Queues the first request separately from retries so it doesn't wait for their backoff.
	 * Attempt zero also lets uninstall send a pending request before clearing the cron events.
	 *
	 * @since 1.13.0
	 *
	 * @param string $secret_id  Site secret identifier.
	 * @param bool   $must_queue Keep the notice for an HTTPS admin visit even if cron cannot run.
	 * @param bool   $added Whether this call created the notification.
	 *
	 * @return bool Whether the notification is queued for delivery.
	 */
	public function queue_saas_revoke( $secret_id, $must_queue = false, &$added = false ) {
		$valid = is_string( $secret_id ) && '' !== $secret_id && ( $must_queue || has_action( $this->retry_hook_name ) );
		if ( ! $valid ) {
			return false;
		}

		/**
		 * Whether WP-Cron should notify TrustedLogin in the background.
		 *
		 * @since 1.13.0
		 *
		 * @param bool $defer Return true to wait for a cron run. Default false.
		 */
		$defer = $must_queue || apply_filters( 'trustedlogin/' . $this->config->ns() . '/defer_revoke', false );
		if ( ! $defer ) {
			return false;
		}

		$queued = $this->queue->enqueue( $secret_id, 0, $added );
		if ( ! $queued || ! $added ) {
			return $queued;
		}

		$this->schedule_initial_revoke();
		$needs_fallback = ! $must_queue && ! wp_next_scheduled( $this->retry_hook_name, array( 'initial' ) );
		if ( $needs_fallback ) {
			$this->queue->finish( $secret_id, 0, null );
			return false;
		}

		return true;
	}

	/**
	 * First attempts run independently of the retry backoff.
	 *
	 * @since 1.13.0
	 */
	private function schedule_initial_revoke() {
		$args = array( 'initial' );
		$next = wp_next_scheduled( $this->retry_hook_name, $args );
		if ( ! $next ) {
			wp_schedule_single_event( time(), $this->retry_hook_name, $args );
		}
	}

	/**
	 * Queue a deferred SaaS-revoke retry for a secret_id whose initial
	 * sync failed. {@see Revoker::revoke()} calls this when
	 * SiteAccess::revoke returns WP_Error so the local delete can complete
	 * without losing the SaaS-side cleanup.
	 *
	 * @since 1.10.0
	 *
	 * @param string $secret_id Site secret identifier.
	 * @param int    $attempt   1-indexed attempt counter.
	 *
	 * @return bool Whether the retry was saved.
	 */
	public function queue_saas_revoke_retry( $secret_id, $attempt = 1 ) {
		if ( ! is_string( $secret_id ) || '' === $secret_id ) {
			return false;
		}

		$attempt = max( 1, (int) $attempt );
		$added   = false;
		$saved   = $this->queue->enqueue( $secret_id, $attempt, $added );
		if ( ! $saved ) {
			$this->logging->log( 'Could not save the pending revoke retry.', __METHOD__, 'error' );
			return false;
		}

		if ( ! wp_next_scheduled( $this->retry_hook_name ) ) {
			wp_schedule_single_event( time() + $this->retry_backoff_seconds( $attempt ), $this->retry_hook_name );
		}

		return true;
	}

	/**
	 * Hooked Action: process the pending SaaS-revoke queue.
	 *
	 * For each queued secret_id, retry the SiteAccess::revoke call.
	 * Successes drop from the queue.
	 * After the first failure, allow up to {@see self::MAX_SAAS_REVOKE_RETRIES}
	 * retries. Log and drop a notification if the last retry fails.
	 *
	 * @since 1.10.0
	 * @since 1.13.0 Added the initial batch.
	 *
	 * @param string $batch 'initial' for new requests, empty for retries.
	 */
	public function retry_saas_revoke( $batch = '' ) {
		$eligible = $this->config->meets_ssl_requirement();
		if ( ! $eligible ) {
			return;
		}

		// A vendor can start multiple Clients for one namespace. Each hook firing owns one batch.
		$hook = $this->retry_hook_name;
		if ( current_filter() === $hook ) {
			$run = did_action( $hook );
			if ( isset( $GLOBALS['trustedlogin_retry_runs'][ $hook ] ) && $GLOBALS['trustedlogin_retry_runs'][ $hook ] === $run ) {
				return;
			}
			$GLOBALS['trustedlogin_retry_runs'][ $hook ] = $run;
		}

		$this->send_pending_revokes( 'initial' === $batch, false );
	}

	/**
	 * Cron drains a batch. An admin page attempts just one notification with a short timeout.
	 *
	 * @since 1.13.0
	 *
	 * @param bool $initial        Whether to send first attempts instead of retries.
	 * @param bool $admin_recovery Whether this is a fallback on an admin page.
	 */
	private function send_pending_revokes( $initial, $admin_recovery ) {
		$queue = $this->queue->read();
		if ( empty( $queue ) ) {
			return;
		}

		$revoker      = new Revoker( $this->config, $this->logging );
		$timeout      = $admin_recovery ? Revoker::FOREGROUND_TIMEOUT : null;
		$remaining    = null;
		$next_attempt = null;

		foreach ( $queue as $secret_id => $attempt ) {
			if ( $admin_recovery && null !== $remaining ) {
				break;
			}

			$secret_id = (string) $secret_id;
			$attempt   = (int) $attempt;
			$is_new    = 0 === $attempt;
			if ( $initial !== $is_new ) {
				continue;
			}

			// An extension can cancel a later notice while an earlier DELETE is in flight.
			$lock = RevokeLock::acquire( $this->config->ns(), $secret_id );
			if ( ! $lock ) {
				continue;
			}
			$current = $this->queue->read( true );
			if ( ! isset( $current[ $secret_id ] ) || $current[ $secret_id ] !== $queue[ $secret_id ] ) {
				unset( $lock );
				continue;
			}

			$ok           = ! is_wp_error( $revoker->send_saas_revoke( $secret_id, $timeout ) );
			$next_attempt = null;
			if ( $ok ) {
				$this->logging->log( 'Pending SaaS revoke succeeded after ' . $attempt . ' retries.', __METHOD__, 'notice' );
			} elseif ( $attempt >= self::MAX_SAAS_REVOKE_RETRIES ) {
				$this->logging->log( 'Pending SaaS revoke gave up after ' . self::MAX_SAAS_REVOKE_RETRIES . ' retries. Dropping from retry queue.', __METHOD__, 'error' );
			} else {
				$next_attempt = $attempt + 1;
			}

			$remaining = $this->queue->finish( $secret_id, $queue[ $secret_id ], $next_attempt, $admin_recovery );
			unset( $lock );
		}

		if ( null === $remaining ) {
			return;
		}

		$resume_initial = $admin_recovery && in_array( 0, $remaining, true );
		if ( $resume_initial ) {
			$this->schedule_initial_revoke();
		}

		$highest_attempt = $remaining ? max( $remaining ) : 0;
		$needs_retry     = $highest_attempt > 0 && ! wp_next_scheduled( $this->retry_hook_name );
		if ( $needs_retry ) {
			// When the one admin retry leaves the queue, the other due retries need no new delay.
			$continue_batch = $admin_recovery && ! $initial && null === $next_attempt;
			$next_delay     = $continue_batch ? 0 : $this->retry_backoff_seconds( $highest_attempt );
			wp_schedule_single_event( time() + $next_delay, $this->retry_hook_name );
		}
	}

	/**
	 * Schedule a cron job to revoke access for a specific support user.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $expiration_timestamp The timestamp when the cron job should run.
	 * @param string $identifier_hash The unique identifier for the WP_User created {@see Encryption::get_random_hash()}.
	 *
	 * @return bool True if the cron job was scheduled, false if not.
	 */
	public function schedule( $expiration_timestamp, $identifier_hash ) {

		$hash = Encryption::hash( $identifier_hash );

		if ( is_wp_error( $hash ) ) {
			$this->logging->log( $hash, __METHOD__ );

			return false;
		}

		$args = array( $hash, 'expiry' );

		/**
		 * Whether the event was scheduled.
		 *
		 * @var bool|\WP_Error|null $scheduled_expiration
		 */
		$scheduled_expiration = wp_schedule_single_event( $expiration_timestamp, $this->hook_name, $args );

		if ( is_wp_error( $scheduled_expiration ) ) {
			$this->logging->log( 'Scheduling expiration failed: ' . sanitize_text_field( $scheduled_expiration->get_error_message() ), __METHOD__, 'error' );

			return false;
		}

		// Older WordPress versions return null even after adding the event.
		$next      = wp_next_scheduled( $this->hook_name, $args );
		$scheduled = false !== $next;
		if ( ! $scheduled ) {
			$this->logging->log( 'Could not schedule the support user expiration.', __METHOD__, 'warning' );
		}

		return $scheduled;
	}

	/**
	 * Reschedule a cron job to revoke access for a specific support user.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $expiration_timestamp The timestamp when the cron job should run.
	 * @param string $site_identifier_hash The unique identifier for the WP_User created {@see Encryption::get_random_hash()}.
	 *
	 * @return bool
	 */
	public function reschedule( $expiration_timestamp, $site_identifier_hash ) {

		$hash = Encryption::hash( $site_identifier_hash );

		if ( is_wp_error( $hash ) ) {
			$this->logging->log( $hash, __METHOD__ );

			return false;
		}

		$legacy = wp_clear_scheduled_hook( $this->hook_name, array( $hash ) );
		$marked = wp_clear_scheduled_hook( $this->hook_name, array( $hash, 'expiry' ) );

		// Zero means there was no timer to clear. An extension can restore a missing timer.
		$failed = false === $legacy || false === $marked;
		if ( $failed ) {
			$this->logging->log( sprintf( 'Could not clear scheduled hook for %s', $this->hook_name ), __METHOD__, 'error' );
			return false;
		}

		return $this->schedule( $expiration_timestamp, $site_identifier_hash );
	}

	/**
	 * Hooked Action: Revokes access for a specific support user
	 *
	 * @since 1.0.0
	 *
	 * @param string $identifier_hash Identifier hash for the user associated with the cron job.
	 * @param string $reason          SDK expiry timers pass 'expiry'. Explicit revokes omit it.
	 *
	 * @return void
	 */
	public function revoke( $identifier_hash, $reason = '' ) {

		$this->logging->log( 'Running cron job to disable user. ID: ' . $identifier_hash, __METHOD__, 'notice' );

		// The same hook also handles explicit revocations from the dashboard.
		$scheduled = 'expiry' === $reason && 'all' !== $identifier_hash;
		if ( $scheduled ) {
			$support_user = new SupportUser( $this->config, $this->logging );
			$user         = $support_user->get( $identifier_hash );
			$still_active = $user && (int) $support_user->get_expiration( $user ) > time();
			if ( $still_active ) {
				$this->logging->log( 'The grant is still active. Skipping scheduled cleanup.', __METHOD__, 'notice' );
				return;
			}
		}

		$revoker = new Revoker( $this->config, $this->logging );
		$revoker->revoke( $identifier_hash, false, $scheduled );
	}
}
