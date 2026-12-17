<?php
/**
 * Pending revoke notifications for one integration on the current site.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores attempt counts in the format shared with older Clients.
 *
 * @internal
 * @since 1.13.0
 */
final class RevokeQueue {

	/**
	 * Site option holding the pending grant IDs.
	 *
	 * @var string
	 */
	private $key;

	/**
	 * Integration namespace.
	 *
	 * @var string
	 */
	private $ns;

	/**
	 * Select the integration queue.
	 *
	 * @param string $ns Integration namespace.
	 */
	public function __construct( $ns ) {
		$this->ns  = $ns;
		$this->key = 'tl_' . $ns . '_pending_saas_revoke';
	}

	/**
	 * Only the presence flag needs to be loaded on ordinary admin pages.
	 *
	 * @return bool
	 */
	public function has_work() {
		$options = wp_load_alloptions();
		return isset( $options[ $this->key . '_active' ] );
	}

	/**
	 * Read pending notifications, including any outstanding fallback writes.
	 *
	 * @param bool $refresh Discard cached options after a remote request.
	 * @return array<string, int> Pending grant IDs and their attempt counts.
	 */
	public function read( $refresh = false ) {
		if ( $refresh ) {
			$this->refresh_option( $this->key );
			$this->refresh_option( $this->key . '_fallback' );
		}

		$queue    = $this->read_option( $this->key );
		$fallback = $this->read_option( $this->key . '_fallback' );
		foreach ( $fallback as $id => $attempt ) {
			if ( -1 === $attempt ) {
				unset( $queue[ $id ] );
			} else {
				$queue[ $id ] = $attempt;
			}
		}
		return $queue;
	}

	/**
	 * Keep only changes the primary option could not store in a separate option.
	 * A count of -1 suppresses a completed or cancelled notification until the
	 * primary option accepts writes again.
	 *
	 * @param array<string, int> $queue Desired notifications.
	 */
	private function save( array $queue ) {
		$before = $this->read_option( $this->key );
		$this->write_option( $this->key, $queue );
		$stored   = $this->read_option( $this->key );
		$fallback = array();
		foreach ( $queue as $id => $attempt ) {
			if ( ! isset( $stored[ $id ] ) || $stored[ $id ] !== $attempt ) {
				$fallback[ $id ] = $attempt;
			}
		}
		foreach ( array_diff_key( $before, $queue ) as $id => $attempt ) {
			if ( isset( $stored[ $id ] ) ) {
				$fallback[ $id ] = -1;
			}
		}
		$this->write_option( $this->key . '_fallback', $fallback );

		$pending = $this->read();
		if ( $pending ) {
			update_option( $this->key . '_active', 1, true );
		} else {
			delete_option( $this->key . '_active' );
		}
	}

	/**
	 * Add one notification without resetting an existing retry's backoff.
	 *
	 * @param string $id Grant ID.
	 * @param int    $attempt Zero for initial delivery.
	 * @param bool   $added Whether this call created the entry.
	 * @return bool Whether the requested work is stored.
	 */
	public function enqueue( $id, $attempt, &$added ) {
		$added = false;
		$lock  = RevokeLock::acquire( $this->ns );
		if ( ! $lock ) {
			return false;
		}

		$queue = $this->read( true );
		$known = isset( $queue[ $id ] );
		if ( $known && 0 === $attempt ) {
			return true;
		}

		$queue[ $id ] = $attempt;
		$this->save( $queue );
		$stored = $this->read( true );
		$saved  = isset( $stored[ $id ] ) && $stored[ $id ] === $attempt;
		$added  = $saved && ! $known;
		return $saved;
	}

	/**
	 * Commit an outcome while still holding the grant lock. Preserve changes
	 * made by other writers during the request.
	 *
	 * @param string   $id Grant ID.
	 * @param int      $observed Attempt count before sending.
	 * @param int|null $next Next attempt count, or null to remove the notice.
	 * @param bool     $rotate Move a failed admin attempt behind the remaining notices.
	 * @return array Pending work.
	 */
	public function finish( $id, $observed, $next, $rotate = false ) {
		$lock  = RevokeLock::acquire( $this->ns );
		$queue = $this->read( true );
		if ( ! $lock || ! isset( $queue[ $id ] ) || $queue[ $id ] !== $observed ) {
			return $queue;
		}

		if ( $rotate || null === $next ) {
			unset( $queue[ $id ] );
		}
		if ( null !== $next ) {
			$queue[ $id ] = $next;
		}

		$this->save( $queue );
		return $this->read( true );
	}

	/**
	 * Before extending, require physical removal so even older queue readers
	 * cannot deliver an obsolete notification. After sync, also cover entries
	 * queued while the service was responding.
	 *
	 * @param string   $id Grant ID.
	 * @param bool     $synced Whether the service has accepted the extension.
	 * @param int|null $previous Attempt count to restore if the extension fails.
	 * @return bool Whether cancellation was confirmed.
	 */
	public function cancel( $id, $synced = false, &$previous = null ) {
		$lock = RevokeLock::acquire( $this->ns );
		if ( ! $lock ) {
			return false;
		}

		$queue    = $this->read( true );
		$primary  = $this->read_option( $this->key );
		$previous = isset( $queue[ $id ] ) ? $queue[ $id ] : null;
		$hidden   = ! $synced && isset( $primary[ $id ] );
		if ( null === $previous && ! $hidden ) {
			return true;
		}

		unset( $queue[ $id ] );
		if ( $hidden ) {
			unset( $primary[ $id ] );
			$this->write_option( $this->key, $primary );
			$stored = $this->read_option( $this->key );
			if ( isset( $stored[ $id ] ) ) {
				return false;
			}
		}
		$this->save( $queue );
		$remaining = $this->read( true );
		return ! isset( $remaining[ $id ] );
	}

	/**
	 * Discard positive and negative cache entries when another worker may have written.
	 *
	 * @param string $key Option name.
	 */
	private function refresh_option( $key ) {
		$missing = wp_cache_get( 'notoptions', 'options' );
		if ( isset( $missing[ $key ] ) ) {
			unset( $missing[ $key ] );
			wp_cache_set( 'notoptions', $missing, 'options' );
		}
		wp_cache_delete( $key, 'options' );
	}

	/**
	 * Read a queue option.
	 *
	 * @param string $key Option name.
	 * @return array<string, int>
	 */
	private function read_option( $key ) {
		$value = get_option( $key, array() );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Remove empty queue options.
	 *
	 * @param string             $key   Option name.
	 * @param array<string, int> $value Grant IDs and attempt counts.
	 */
	private function write_option( $key, array $value ) {
		if ( $value ) {
			update_option( $key, $value, false );
			return;
		}

		$exists = false !== get_option( $key, false );
		if ( $exists ) {
			delete_option( $key );
			// Core can cache a missing option even when the database retained the row.
			$this->refresh_option( $key );
		}
	}
}
