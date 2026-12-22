<?php
/**
 * Class SiteAccess
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2021 Katz Web Services, Inc.
 */

namespace TrustedLogin;

use WP_Error;

/**
 * Class SiteAccess
 *
 * @since 1.0.0
 */
class SiteAccess {

	/**
	 * Config instance.
	 *
	 * @since 1.0.0
	 *
	 * @var Config $config
	 */
	private $config;

	/**
	 * Logging instance.
	 *
	 * @since 1.0.0
	 *
	 * @var Logging $logging
	 */
	private $logging;

	/**
	 * Valid action types to use when syncing to TrustedLogin.
	 *
	 * @since 1.0.0
	 *
	 * @var string[]
	 */
	private static $sync_actions = array(
		'create',
		'extend',
	);

	/**
	 * Expiry chosen when WordPress scheduled this grant.
	 *
	 * @since 1.13.0
	 *
	 * @var int|false|null
	 */
	private $expiration;

	/**
	 * SiteAccess constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param Config         $config Config instance.
	 * @param Logging        $logging Logging instance.
	 * @param int|false|null $expiration Unix timestamp, false for no expiry, or null to calculate it.
	 */
	public function __construct( Config $config, Logging $logging, $expiration = null ) {
		$this->expiration = $expiration;
		$this->config     = $config;
		$this->logging    = $logging;
	}

	/**
	 * Handles the syncing of newly generated support access to the TrustedLogin servers.
	 *
	 * @since 1.0.0
	 *
	 * @param string $secret_id The unique identifier for this TrustedLogin authorization. {@see Endpoint::generate_secret_id}.
	 * @param string $site_identifier_hash The unique identifier for the WP_User created {@see Encryption::get_random_hash()}.
	 * @param string $action The type of sync this is. Options can be 'create', 'extend'.
	 *
	 * @return true|WP_Error True if successfully created secret on TrustedLogin servers; WP_Error if failed.
	 */
	public function sync_secret( $secret_id, $site_identifier_hash, $action = 'create' ) {

		$logging    = new Logging( $this->config );
		$remote     = new Remote( $this->config, $logging );
		$encryption = new Encryption( $this->config, $remote, $logging );

		if ( ! in_array( $action, self::$sync_actions, true ) ) {
			return new \WP_Error( 'param_error', __( 'Unexpected action value', 'trustedlogin' ) );
		}

		$access_key = $this->get_access_key();

		if ( is_wp_error( $access_key ) ) {
			return $access_key;
		}

		// Ping SaaS and get back tokens.
		$envelope = new Envelope( $this->config, $encryption );

		$sealed_envelope = $envelope->get( $secret_id, $site_identifier_hash, $access_key, $this->expiration );

		if ( is_wp_error( $sealed_envelope ) ) {
			return $sealed_envelope;
		}

		$api_response = $remote->send( 'sites', $sealed_envelope, 'POST' );

		if ( is_wp_error( $api_response ) ) {
			return $api_response;
		}

		$response_json = $remote->handle_response( $api_response, array( 'success' ) );

		if ( is_wp_error( $response_json ) ) {
			return $response_json;
		}

		if ( empty( $response_json['success'] ) ) {
			return new \WP_Error( 'sync_error', __( 'Support access could not be registered. Please try again in a minute, or contact the plugin\'s support team.', 'trustedlogin' ) );
		}

		$this->check_agent_access( $sealed_envelope['metaData'], $response_json );

		// Opportunistically cache the SaaS-supplied webhook URL. This
		// decouples the webhook target from plugin source, removing the
		// URL-scrape attack surface. Older SaaS without the field is
		// fine — `webhookUrl` is intentionally NOT in handle_response()'s
		// required-fields list, so absent/null/empty values silently
		// preserve any existing cache. SaaS-controlled response shape
		// is not treated as a deliberate clear signal; that requires
		// an authenticated structured envelope deferred to a future
		// release.
		if ( isset( $response_json['webhookUrl'] ) ) {
			$candidate = $response_json['webhookUrl'];
			$sanitized = Config::sanitize_webhook_url( $candidate );

			if ( '' !== $sanitized ) {
				$option_key = sprintf( Config::WEBHOOK_URL_OPTION_KEY_TEMPLATE, $this->config->ns() );
				update_option( $option_key, $sanitized, false );
			} elseif ( is_string( $candidate ) && '' !== $candidate ) {
				// Non-empty string that failed sanitization — log host
				// only via {@see Remote::redact_url}.
				$this->logging->log(
					sprintf( 'TrustedLogin SaaS returned an invalid webhookUrl (rejected by sanitizer); host=%s', Remote::redact_url( $candidate ) ),
					__METHOD__,
					'warning'
				);
			}
			// Silent on null / empty / type-mismatch — preserves cache.
		}

		// An empty value records that TrustedLogin answered without a URL;
		// add_option() leaves a cached URL untouched.
		add_option( sprintf( Config::WEBHOOK_URL_OPTION_KEY_TEMPLATE, $this->config->ns() ), '', '', false );

		/**
		 * Runs after access is saved to TrustedLogin.
		 *
		 * @since 1.0.0
		 *
		 * @param array{url:string,action:string} $data The site's URL and the action that was synced.
		 */
		do_action(
			'trustedlogin/' . $this->config->ns() . '/secret/synced',
			array(
				'url'    => get_site_url(),
				'action' => $action,
			)
		);

		return true;
	}

	/**
	 * Tells the agent module when TrustedLogin stored support access without the agent access in the envelope.
	 *
	 * TrustedLogin leaves out metadata that is too large, and then names the fields it kept in `metaDataKept`.
	 *
	 * @since 1.13.0
	 *
	 * @param mixed $metadata Metadata of the envelope.
	 * @param array $response Answer of TrustedLogin.
	 */
	private function check_agent_access( $metadata, $response ) {
		$was_sent = is_array( $metadata ) && isset( $metadata['tl_agent'] );
		$is_lost  = isset( $response['metaDataKept'] ) && is_array( $response['metaDataKept'] ) && ! in_array( 'tl_agent', $response['metaDataKept'], true );
		$agent    = $was_sent && $is_lost ? AgentAccess::get_owner( $this->config->ns() ) : null;

		if ( $agent ) {
			$agent->on_handle_lost();
		}
	}

	/**
	 * Gets the shareable access key
	 *
	 * - For licensed plugins or themes, a hashed customer's license key is the access key.
	 * - For plugins or themes without license keys, the accessKey is generated for the site.
	 *
	 * @uses SiteAccess::get_license_key()
	 * @uses SiteAccess::generate_access_key()
	 *
	 * @since 1.0.0
	 *
	 * @return string|WP_Error $access_key, if exists. Either a hashed license key or a generated hash. If error occurs, returns null.
	 */
	public function get_access_key() {

		// If there's a license, return a hash of the license.
		$license_key = $this->get_license_key( true );

		if ( $license_key && ! is_wp_error( $license_key ) ) {
			return $license_key;
		}

		return $this->generate_access_key();
	}

	/**
	 * Get the license key for the current user.
	 *
	 * @since 1.0.0
	 *
	 * @param bool $hashed Should the value be hashed using SHA256? Default false.
	 *
	 * @return string|null|WP_Error License key (hashed if $hashed is true) or null if not found. Returns WP_Error if error occurs.
	 */
	public function get_license_key( $hashed = false ) {

		// Get the license key from the settings.
		$license_key_config = $this->config->get_setting( 'auth/license_key', null );

		/**
		 * Filter: Allow for over-riding the 'accessKey' sent to SaaS platform.
		 *
		 * @since 1.0.0
		 * @since 1.4.0 Fixed typo in filter name.
		 *
		 * @param string|null $license_key
		 */
		$license_key = apply_filters( 'trustedlogin/' . $this->config->ns() . '/license_key', $license_key_config );

		if ( empty( $license_key ) ) {
			return null;
		}

		if ( ! is_string( $license_key ) ) {
			$this->logging->log(
				'',
				'',
				'error',
				array(
					'$license from Config'    => $license_key_config,
					'$license after filter: ' => $license_key,
				)
			);

			return new \WP_Error( 'invalid_license_key', 'License key was not a string.' );
		}

		if ( $hashed ) {
			return hash( 'sha256', $license_key );
		}

		return $license_key;
	}

	/**
	 * Generates an accessKey that can be copy-pasted to support to give them access via TrustedLogin
	 *
	 * Access Keys can only be used by authenticated support agents to request logged access to a site via their TrustedLogin plugin.
	 *
	 * @since 1.0.0
	 *
	 * @return  string|WP_Error  Access Key prepended with TL, or something went wrong.
	 */
	private function generate_access_key() {
		return Encryption::hash( get_current_blog_id() . get_site_url() . $this->config->get_setting( 'auth/api_key' ), 32 );
	}

	/**
	 * Revoke a site in TrustedLogin
	 *
	 * @since 1.0.0
	 * @since 1.11.0 Added the `$timeout` parameter.
	 *
	 * @param string   $secret_id ID of site secret identifier to be removed from TrustedLogin.
	 * @param Remote   $remote Instance of the Remote class.
	 * @param int|null $timeout Optional. Request timeout in seconds. Default: null, the {@see Remote::send()} default.
	 *
	 * @return true|\WP_Error Was the sync to TrustedLogin successful? True without a request when the site does not meet the SSL requirement.
	 */
	public function revoke( $secret_id, Remote $remote, $timeout = null ) {

		if ( ! $this->config->meets_ssl_requirement() ) {
			$this->logging->log( 'Not notifying TrustedLogin about revoked site due to SSL requirements.', __METHOD__, 'info' );

			return true;
		}

		try {
			$api_response = $remote->send( 'sites/' . $secret_id, array(), 'DELETE', array(), $timeout );
		} catch ( \Error $error ) {
			// An HTTP filter can throw a PHP error. Local removal must still run.
			return new \WP_Error( 'wp_remote_request_exception', 'The revoke request could not be sent.' );
		}

		if ( is_wp_error( $api_response ) ) {
			return $api_response;
		}

		// Only the service can distinguish an expired grant from a missing or misrouted one.
		$status = (int) wp_remote_retrieve_response_code( $api_response );
		if ( 404 === $status ) {
			$body = json_decode( wp_remote_retrieve_body( $api_response ), true );
			if ( isset( $body['code'] ) && 'grant_expired' === $body['code'] ) {
				return true;
			}
		}

		$response = $remote->handle_response( $api_response );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		return true;
	}
}
