<?php
/**
 * Vendor signature keys: fetch, check and cache.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Client;
use TrustedLogin\Config;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches the vendor's signature key list from the configured vendor website
 * and caches it in an option that is read and written by direct SQL only, so
 * a persistent object cache never serves an old copy.
 */
final class Keys {

	const DEFAULT_ENDPOINT = '/trustedlogin/v1/signature_keys';

	/** Key status is trusted until the list's `generated_at` plus this many seconds. */
	const TRUST_SECONDS = 600;

	/** How far in the future a new list's `generated_at` may be, for a vendor whose clock is fast. */
	const CLOCK_TOLERANCE = 60;

	/** A cached list this old is refreshed during calls. */
	const REFRESH_AGE = 540;

	/** At most one refresh per namespace in this many seconds. */
	const GATE_SECONDS = 30;

	const KNOWN_STATUSES = array( 'active', 'retired', 'revoked' );

	/** Status of a key whose status in the list is not known to this version. It allows no call and ends no grant. */
	const UNKNOWN = 'unknown';

	/** Type of a key that names none. */
	const TYPE = 'ed25519';

	/** Whole-chain fetch budget in seconds. */
	const FETCH_BUDGET = 3.0;

	/**
	 * Config.
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Storage.
	 *
	 * @var Storage
	 */
	private $storage;

	/**
	 * Constructor.
	 *
	 * @param Config  $config  Config.
	 * @param Storage $storage Storage.
	 */
	public function __construct( Config $config, Storage $storage ) {
		$this->config  = $config;
		$this->storage = $storage;
	}

	/**
	 * The vendor website that is the trust source for keys.
	 *
	 * @return string
	 */
	public function vendor_website(): string {
		$website = (string) $this->config->get_setting( 'vendor/website', '' );

		/** This filter is documented in src/Encryption.php */
		return (string) apply_filters( 'trustedlogin/' . $this->config->ns() . '/vendor/public_key/website', $website );
	}

	/**
	 * URL of the key list.
	 *
	 * @return string
	 */
	public function list_url(): string {
		/**
		 * Filters the REST route of the vendor's signature key list.
		 *
		 * @since 1.13.0
		 *
		 * @param string $endpoint Route. Default `/trustedlogin/v1/signature_keys`.
		 */
		$endpoint = (string) apply_filters( 'trustedlogin/' . $this->config->ns() . '/vendor/signature_keys/endpoint', self::DEFAULT_ENDPOINT );

		return add_query_arg( array( 'rest_route' => $endpoint ), trailingslashit( $this->vendor_website() ) );
	}

	/**
	 * Fetches and validates the key list. Stores it in the cache on success,
	 * on a site that has had an agent grant.
	 *
	 * @return array|WP_Error The list: generated_at and keys keyed by id.
	 */
	public function fetch() {
		$started = microtime( true );
		$url     = $this->list_url();
		$origin  = wp_parse_url( $url );

		if ( empty( $origin['scheme'] ) || 'https' !== strtolower( $origin['scheme'] ) || empty( $origin['host'] ) ) {
			return new WP_Error( 'key_list_not_https', 'The vendor key list must be served over HTTPS.' );
		}

		$origin_host = strtolower( $origin['host'] );
		$bare_host   = ( 0 === strpos( $origin_host, 'www.' ) ) ? substr( $origin_host, 4 ) : $origin_host;
		$allowed     = array( $bare_host, 'www.' . $bare_host );

		$response = null;

		for ( $hop = 0; $hop <= 2; $hop++ ) {
			$left = self::FETCH_BUDGET - ( microtime( true ) - $started );

			if ( $left <= 0.05 ) {
				return new WP_Error( 'key_list_timeout', 'The vendor key list did not arrive in time.' );
			}

			$response = wp_safe_remote_get(
				$url,
				array(
					'timeout'     => $left,
					'redirection' => 0,
					'user-agent'  => 'TrustedLogin-SDK/' . Client::VERSION,
					'headers'     => array( 'Accept' => 'application/json' ),
				)
			);

			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( $code < 300 || $code >= 400 ) {
				break;
			}

			if ( 2 === $hop ) {
				return new WP_Error( 'key_list_redirects', 'Too many redirects for the vendor key list.' );
			}

			$location = (string) wp_remote_retrieve_header( $response, 'location' );
			$next     = wp_parse_url( $location );

			if ( empty( $next['scheme'] ) || 'https' !== strtolower( $next['scheme'] ) || empty( $next['host'] ) || ! in_array( strtolower( $next['host'] ), $allowed, true ) || isset( $next['user'] ) || isset( $next['port'] ) ) {
				return new WP_Error( 'key_list_redirect_refused', 'The vendor key list redirected somewhere it may not.' );
			}

			$url = $location;
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return new WP_Error( 'key_list_status', 'The vendor key list could not be fetched.' );
		}

		$key_list = self::parse( (string) wp_remote_retrieve_body( $response ), time() );

		if ( is_wp_error( $key_list ) ) {
			return $key_list;
		}

		if ( $this->storage->installed() ) {
			$this->store( $key_list );
		}

		return $key_list;
	}

	/**
	 * Validates a key list document. The vendor's site can be newer than this
	 * SDK, so names it adds to the list are ignored, a key of another type is
	 * skipped, and one with another status is kept as unknown. An entry of a
	 * kind that this version knows has to be right.
	 *
	 * @param string $body JSON.
	 * @param int    $now  Current time.
	 *
	 * @return array|WP_Error
	 */
	public static function parse( string $body, int $now ) {
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) || ! isset( $data['generated_at'], $data['keys'] ) || ! is_int( $data['generated_at'] ) || ! is_array( $data['keys'] ) ) {
			return new WP_Error( 'key_list_invalid', 'The vendor key list is not valid.' );
		}

		$generated_at = $data['generated_at'];

		if ( $generated_at < $now - self::TRUST_SECONDS || $generated_at > $now + self::CLOCK_TOLERANCE ) {
			return new WP_Error( 'key_list_stale', 'The vendor key list is too old or dated in the future.' );
		}

		$keys      = array();
		$is_usable = false;

		foreach ( $data['keys'] as $key ) {
			if ( ! is_array( $key ) || ! isset( $key['status'] ) || ! is_string( $key['status'] ) ) {
				return new WP_Error( 'key_list_invalid', 'The vendor key list is not valid.' );
			}

			if ( self::TYPE !== ( $key['type'] ?? self::TYPE ) ) {
				continue;
			}

			$is_known = in_array( $key['status'], self::KNOWN_STATUSES, true );
			$is_right = isset( $key['id'], $key['public_key'] )
				&& Codec::is_hex( $key['id'], 16 )
				&& Codec::is_hex( $key['public_key'], 64 )
				&& Codec::key_id( (string) hex2bin( $key['public_key'] ) ) === $key['id'];

			if ( $is_known && ! $is_right ) {
				return new WP_Error( 'key_list_invalid', 'The vendor key list is not valid.' );
			}

			if ( $is_right ) {
				$is_usable          = $is_usable || $is_known;
				$keys[ $key['id'] ] = array(
					'public_key' => $key['public_key'],
					'status'     => $is_known ? $key['status'] : self::UNKNOWN,
				);
			}
		}

		if ( ! $is_usable ) {
			return new WP_Error( 'key_list_invalid', 'The vendor key list has no key that this site can use.' );
		}

		return array(
			// A fast clock at the vendor does not make this site trust the list for longer.
			'generated_at' => min( $generated_at, $now ),
			'keys'         => $keys,
		);
	}

	/**
	 * Writes the cache row.
	 *
	 * @param array $key_list Parsed list.
	 *
	 * @return void
	 */
	public function store( array $key_list ): void {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cache row read and written only by direct SQL.
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)",
				$this->storage->option( 'keys' ),
				wp_json_encode( $key_list )
			)
		);
	}

	/**
	 * Reads the cache row.
	 *
	 * @return array|null
	 */
	public function cached(): ?array {
		global $wpdb;

		$raw = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Cache row read and written only by direct SQL.
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->storage->option( 'keys' ) )
		);

		if ( ! is_string( $raw ) ) {
			return null;
		}

		$key_list = json_decode( $raw, true );

		if ( ! is_array( $key_list ) || ! isset( $key_list['generated_at'], $key_list['keys'] ) || ! is_array( $key_list['keys'] ) ) {
			return null;
		}

		return $key_list;
	}

	/**
	 * Whether key statuses in a list may still be trusted.
	 *
	 * @param array|null $key_list List.
	 * @param int        $now  Current time.
	 *
	 * @return bool
	 */
	public static function trusted( ?array $key_list, int $now ): bool {
		return is_array( $key_list ) && $now <= (int) $key_list['generated_at'] + self::TRUST_SECONDS;
	}

	/**
	 * Status of a pinned key in a list: active, retired, revoked, unknown or missing.
	 *
	 * @param array  $key_list    List.
	 * @param string $key_id  Key id.
	 * @param string $key_pub Hex public key.
	 *
	 * @return string
	 */
	public static function status( array $key_list, string $key_id, string $key_pub ): string {
		if ( ! isset( $key_list['keys'][ $key_id ] ) || ! hash_equals( (string) $key_list['keys'][ $key_id ]['public_key'], $key_pub ) ) {
			return 'missing';
		}

		return (string) $key_list['keys'][ $key_id ]['status'];
	}

	/**
	 * Claims the namespace refresh gate. One request in 30 seconds wins.
	 *
	 * @param int $now Current time.
	 *
	 * @return bool
	 */
	public function claim_refresh( int $now ): bool {
		global $wpdb;

		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Gate row read and written only by direct SQL.
			$wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %d WHERE option_name = %s AND CAST(option_value AS UNSIGNED) <= %d",
				$now,
				$this->storage->option( 'keyfetch' ),
				$now - self::GATE_SECONDS
			)
		);

		return 1 === $changed;
	}

	/**
	 * Whether a request that claimed the gate can still be fetching the list.
	 *
	 * @param int $now Current time.
	 *
	 * @return bool
	 */
	private function refreshing( int $now ): bool {
		global $wpdb;

		$claimed = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Gate row read and written only by direct SQL.
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $this->storage->option( 'keyfetch' ) )
		);

		return $now - $claimed <= self::FETCH_BUDGET + 1;
	}

	/**
	 * The key list for a call: the cache, refreshed through the gate once it
	 * is 9 minutes old.
	 *
	 * @param int $now Current time.
	 *
	 * @return array|string The list, or a refusal code when no list can be trusted: `busy` while another
	 *                      request fetches it, and `keys_unavailable` when the vendor's site gave none.
	 */
	public function for_call( int $now ) {
		$key_list = $this->cached();
		$refusal  = 'keys_unavailable';

		if ( ! is_array( $key_list ) || $now - (int) $key_list['generated_at'] >= self::REFRESH_AGE ) {
			if ( $this->claim_refresh( $now ) ) {
				$fresh    = $this->fetch();
				$key_list = is_wp_error( $fresh ) ? $key_list : $fresh;
			} else {
				$refusal  = $this->refreshing( $now ) ? 'busy' : $refusal;
				$key_list = $this->cached();
			}
		}

		return self::trusted( $key_list, $now ) ? $key_list : $refusal;
	}
}
