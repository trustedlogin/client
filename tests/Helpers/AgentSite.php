<?php
/**
 * A customer site with one vendor, "Acme", that turned agent access on.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Tests\Helpers;

use TrustedLogin\Agent\Agent;
use TrustedLogin\Agent\Codec;
use TrustedLogin\Client;
use TrustedLogin\Config;

/**
 * Used by the PHPUnit process and by the PHP processes a test starts, so it keeps
 * what they share in the database. Values are read and written with SQL because
 * each process has its own options cache.
 */
final class AgentSite {

	const NS = 'acme-support';

	const HOME = 'https://tl-customer.test';

	const ROUTE = '/trustedlogin/v1/acme-support/agent';

	/** Signing keys the vendor site publishes. */
	const KEY_LIST = 'tl_test_vendor_keys';

	/** How often the vendor site was asked for its signing keys. */
	const KEY_LIST_SERVED = 'tl_test_vendor_keys_served';

	/** Envelopes the TrustedLogin service holds, by secret ID. */
	const ENVELOPES = 'tl_test_service_envelopes';

	/** Logins the service holds until the site checks in. */
	const HOLDS = 'tl_test_service_holds';

	/** Logins the service counted. */
	const LOGINS = 'tl_test_service_logins';

	/** Check-ins the service received. */
	const CHECKINS = 'tl_test_service_checkins';

	/** HTTP status the service answers check-ins with while it is down. */
	const CHECKIN_FAILS = 'tl_test_service_checkin_fails';

	/** Code with which the service refuses check-ins of agent runs, with HTTP status 409. */
	const CHECKIN_REFUSED = 'tl_test_service_checkin_refused';

	/** An option that the operation `sdk-test-write` tries to change. */
	const CANARY = 'tl_test_canary';

	/**
	 * HTTP requests this process tried to send: `url` and `args`.
	 *
	 * @var array[]
	 */
	public static $requests = array();

	/**
	 * Envelopes this process sent to the service, whether it took them or not.
	 *
	 * @var array[]
	 */
	public static $envelopes = array();

	/**
	 * HTTP status with which the service refuses new envelopes. 0 when it takes them.
	 *
	 * @var int
	 */
	public static $refuse_envelopes = 0;

	/**
	 * The metadata fields the service keeps when it can't store them all. Null when it stores them all and says nothing.
	 *
	 * @var string[]|null
	 */
	public static $keeps_metadata = null;

	/**
	 * The vendor's encryption key pair.
	 *
	 * @var string
	 */
	private static $box = '';

	/**
	 * Whether `sdk-test-stop` ran in this request.
	 *
	 * @var bool
	 */
	private static $is_stopping = false;

	/**
	 * Starts the vendor's plugin on this site.
	 *
	 * @param array $agent    Changes to the vendor's `agent` settings.
	 * @param array $settings Changes to its other settings.
	 *
	 * @return Client
	 */
	public static function start( array $agent = array(), array $settings = array() ): Client {
		self::$requests         = array();
		self::$envelopes        = array();
		self::$refuse_envelopes = 0;
		self::$keeps_metadata   = null;

		$_SERVER['HTTPS'] = 'on';

		// Every request starts without copies of the SDK.
		unset( $GLOBALS['trustedlogin_agent_copies'] );

		foreach ( array( 'home', 'siteurl' ) as $option ) {
			add_filter(
				'pre_option_' . $option,
				static function () {
					return self::HOME;
				}
			);
		}

		add_filter( 'pre_http_request', array( __CLASS__, 'answer' ), PHP_INT_MAX - 10, 3 );
		add_action( 'trustedlogin/' . self::NS . '/agent/register_operations', array( __CLASS__, 'register_operations' ) );
		add_action( 'shutdown', array( __CLASS__, 'save_for_another_plugin' ) );

		$client = new Client( new Config( array_merge( self::settings( $agent ), $settings ) ) );

		// Every request starts with a new REST server, which registers the routes of the plugins loaded now.
		$GLOBALS['wp_rest_server'] = null;
		rest_get_server();

		return $client;
	}

	/**
	 * The vendor's configuration.
	 *
	 * @param array $agent Changes to the `agent` settings.
	 *
	 * @return Config
	 */
	public static function config( array $agent = array() ): Config {
		return new Config( self::settings( $agent ) );
	}

	/**
	 * The vendor's settings.
	 *
	 * @param array $agent Changes to the `agent` settings.
	 *
	 * @return array
	 */
	public static function settings( array $agent = array() ): array {
		return array(
			'auth'   => array(
				'api_key'     => '0123456789abcdef',
				'license_key' => 'local-test',
			),
			'vendor' => array(
				'namespace'   => self::NS,
				'title'       => 'Acme',
				'email'       => 'support@example.com',
				'website'     => 'https://tl-vendor.test',
				'support_url' => 'https://tl-vendor.test/support/',
			),
			'role'   => 'editor',
			'agent'  => array_merge(
				array(
					'enabled'     => true,
					'ai_provider' => array(
						'name'        => 'Example AI',
						'privacy_url' => 'https://ai.example.com/privacy',
					),
				),
				$agent
			),
		);
	}

	/**
	 * The vendor's own operation, and some that test the guard, the slots and the check of the result.
	 *
	 * @param \TrustedLogin\Agent\Registrar $registrar Registrar.
	 *
	 * @return void
	 */
	public static function register_operations( $registrar ) {
		$output = static function ( array $properties ) {
			return array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => $properties,
			);
		};

		$registrar->add(
			'get-settings',
			array(
				'label'            => 'Read Acme settings',
				'description'      => 'The site title and time zone. Nothing else.',
				'input_schema'     => array(),
				'output_schema'    => $output(
					array(
						'blogname'        => array( 'type' => 'string' ),
						'timezone_string' => array( 'type' => 'string' ),
					)
				),
				'permission'       => '__return_true',
				'execute'          => static function () {
					return array(
						'blogname'        => (string) get_option( 'blogname' ),
						'timezone_string' => (string) get_option( 'timezone_string' ),
					);
				},
				'deadline_seconds' => 5,
			)
		);

		$registrar->add(
			'sdk-test-write',
			array(
				'label'         => 'Test: writes an option',
				'input_schema'  => array(),
				'output_schema' => $output( array( 'wrote' => array( 'type' => 'boolean' ) ) ),
				'permission'    => '__return_true',
				'execute'       => static function () {
					global $wpdb;

					$wrote = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = 'written' WHERE option_name = %s", self::CANARY ) );

					return array( 'wrote' => (bool) $wrote );
				},
			)
		);

		$registrar->add(
			'sdk-test-slow',
			array(
				'label'            => 'Test: sleeps',
				'input_schema'     => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'seconds' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'maximum' => 12,
							'default' => 1,
						),
					),
				),
				'output_schema'    => $output( array( 'slept' => array( 'type' => 'integer' ) ) ),
				'permission'       => '__return_true',
				'execute'          => static function ( $grant, $input ) {
					sleep( (int) $input['seconds'] );

					return array( 'slept' => (int) $input['seconds'] );
				},
				'deadline_seconds' => 15,
			)
		);

		$registrar->add(
			'sdk-test-stop',
			array(
				'label'         => 'Test: prints text and stops PHP',
				'input_schema'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'how' => array(
							'type' => 'string',
							'enum' => array( 'exit', 'json', 'memory', 'time' ),
						),
					),
				),
				'output_schema' => $output( array( 'stopped' => array( 'type' => 'boolean' ) ) ),
				'permission'    => '__return_true',
				'execute'       => array( __CLASS__, 'stop' ),
			)
		);

		$registrar->add(
			'sdk-test-salt',
			array(
				'label'         => 'Test: returns a salt',
				'input_schema'  => array(),
				'output_schema' => $output( array( 'note' => array( 'type' => 'string' ) ) ),
				'permission'    => '__return_true',
				'execute'       => static function () {
					return array( 'note' => 'config: ' . AUTH_KEY . ' end' );
				},
			)
		);

		$registrar->add(
			'sdk-test-mail',
			array(
				'label'         => 'Test: tries mail and HTTP',
				'input_schema'  => array(),
				'output_schema' => $output(
					array(
						'mail'         => array( 'type' => 'boolean' ),
						'http_blocked' => array( 'type' => 'boolean' ),
					)
				),
				'permission'    => '__return_true',
				'execute'       => static function () {
					$mail = wp_mail( 'nobody@example.com', 'x', 'y' );
					$http = wp_remote_get( 'https://tl-vendor.test/' );

					return array(
						'mail'         => (bool) $mail,
						'http_blocked' => is_wp_error( $http ) && 'trustedlogin_agent_no_http' === $http->get_error_code(),
					);
				},
			)
		);
	}

	/**
	 * What another plugin does at the end of each request, when `sdk-test-stop` ran in it.
	 *
	 * @return void
	 */
	public static function save_for_another_plugin() {
		if ( self::$is_stopping ) {
			self::write( self::CANARY, 'saved by another plugin' );
		}
	}

	/**
	 * The operation `sdk-test-stop`. Another plugin has work to save at the end of the request.
	 *
	 * @param \TrustedLogin\Agent\Grant $grant Grant.
	 * @param array                     $input Input.
	 *
	 * @return void
	 */
	public static function stop( $grant, $input ) {
		self::$is_stopping = true;

		echo 'PRINTED BY THE OPERATION';

		switch ( $input['how'] ) {
			case 'exit':
				exit;
			case 'json':
				wp_send_json( array( 'printed' => 'PRINTED BY THE OPERATION' ) );
				break;
			case 'memory':
				ini_set( 'memory_limit', (string) ( memory_get_usage( true ) + 16 * MB_IN_BYTES ) );
				$rows = array();
				while ( true ) {
					$rows[] = str_repeat( 'x', 100 ) . count( $rows );
				}
				break;
			case 'time':
				set_time_limit( 1 );
				while ( true ) {
					continue;
				}
		}
	}

	/**
	 * Sends a signed call through the site's REST server, as a visitor who is not logged in.
	 *
	 * @param array  $signed Headers and body. {@see AgentTestCase::sign()}.
	 * @param string $url    Address to send it to. Default: the `?rest_route=` form.
	 *
	 * @return array{0: int, 1: mixed, 2: string} HTTP status, decoded body and raw body.
	 */
	public static function call( array $signed, string $url = '' ): array {
		$url     = '' === $url ? add_query_arg( 'rest_route', self::ROUTE, home_url( '/' ) ) : $url;
		$request = \WP_REST_Request::from_url( $url );

		$request->set_method( 'POST' );
		$request->set_headers( $signed['headers'] );
		$request->set_body( $signed['body'] );

		$user_id = get_current_user_id();
		wp_set_current_user( 0 );
		self::forget_maintenance();

		$response = rest_do_request( $request );

		wp_set_current_user( $user_id );

		$body = (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) );

		return array( $response->get_status(), json_decode( $body, true ), $body );
	}

	/**
	 * The agent module whose route this site registered.
	 *
	 * @return Agent Or the same class of another copy of the SDK.
	 */
	public static function agent() {
		$routes = rest_get_server()->get_routes();
		$route  = $routes[ self::ROUTE ][0]['callback'][0];

		return self::property( $route, 'agent' );
	}

	/**
	 * Reads a private property.
	 *
	 * @param object $target Object.
	 * @param string $name   Property.
	 *
	 * @return mixed
	 */
	public static function property( $target, string $name ) {
		$property = new \ReflectionProperty( $target, $name );

		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}

		return $property->getValue( $target );
	}

	/**
	 * Lets the next call run the maintenance that every request runs once.
	 *
	 * @return void
	 */
	private static function forget_maintenance() {
		$agent    = self::agent();
		$property = new \ReflectionProperty( $agent, 'maintained' );

		if ( PHP_VERSION_ID < 80100 ) {
			$property->setAccessible( true );
		}

		$property->setValue( $agent, false );
	}

	/**
	 * The vendor's encryption key pair, new for each process that asks for it.
	 *
	 * @return string
	 */
	public static function box(): string {
		if ( '' === self::$box ) {
			self::$box = sodium_crypto_box_keypair();
		}

		return self::$box;
	}

	/**
	 * Reads a shared value.
	 *
	 * @param string $name Option name.
	 *
	 * @return mixed Null when there is none.
	 */
	public static function read( string $name ) {
		global $wpdb;

		return maybe_unserialize( $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ) );
	}

	/**
	 * Reads a shared list.
	 *
	 * @param string $name Option name.
	 *
	 * @return array
	 */
	public static function read_list( string $name ): array {
		$value = self::read( $name );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Writes a shared value, or removes it when it is null.
	 *
	 * @param string $name  Option name.
	 * @param mixed  $value Value.
	 *
	 * @return void
	 */
	public static function write( string $name, $value ) {
		global $wpdb;

		$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) );

		if ( null !== $value ) {
			$wpdb->insert(
				$wpdb->options,
				array(
					'option_name'  => $name,
					'option_value' => maybe_serialize( $value ),
					'autoload'     => 'no',
				)
			);
		}

		wp_cache_delete( $name, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * Answers every HTTP request of this site. Nothing reaches the network.
	 *
	 * @param mixed  $preempt Earlier answer.
	 * @param array  $args    Request.
	 * @param string $url     Address.
	 *
	 * @return array|\WP_Error
	 */
	public static function answer( $preempt, $args, $url ) {
		self::$requests[] = array(
			'url'  => urldecode( (string) $url ),
			'args' => $args,
		);

		$url  = urldecode( (string) $url );
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		if ( 'tl-vendor.test' === $host && false !== strpos( $url, '/trustedlogin/v1/signature_keys' ) ) {
			return self::answer_key_list();
		}

		if ( 'tl-vendor.test' === $host && false !== strpos( $url, '/trustedlogin/v1/public_key' ) ) {
			return self::response( 200, array( 'publicKey' => bin2hex( sodium_crypto_box_publickey( self::box() ) ) ) );
		}

		if ( 'tl-customer.test' === $host && false !== strpos( $url, 'rest_route=' ) ) {
			list( $status, $data ) = self::call(
				array(
					'headers' => $args['headers'],
					'body'    => (string) $args['body'],
				),
				$url
			);

			return self::response( $status, $data );
		}

		if ( 'app.trustedlogin.com' === $host && 0 === strpos( $path, '/api/v1/' ) ) {
			// WordPress runs this filter for each response, but not for one that comes from a plugin, as here.
			return apply_filters( 'http_response', self::answer_service( strtoupper( (string) $args['method'] ), substr( $path, strlen( '/api/v1/' ) ), $args ), $args, $url );
		}

		return new \WP_Error( 'tl_test_blocked', "The tests send no request to {$host}." );
	}

	/**
	 * The vendor site's signing keys.
	 *
	 * @return array|\WP_Error
	 */
	private static function answer_key_list() {
		$keys = self::read( self::KEY_LIST );

		if ( ! is_array( $keys ) ) {
			return new \WP_Error( 'tl_test_no_keys', 'This test published no signing keys.' );
		}

		self::write( self::KEY_LIST_SERVED, (int) self::read( self::KEY_LIST_SERVED ) + 1 );

		return self::response(
			200,
			array(
				'generated_at' => time(),
				'keys'         => $keys,
			)
		);
	}

	/**
	 * The TrustedLogin service: keeps envelopes and counts logins.
	 *
	 * @param string $method HTTP method.
	 * @param string $path   Path under `/api/v1/`.
	 * @param array  $args   Request.
	 *
	 * @return array
	 */
	private static function answer_service( string $method, string $path, array $args ): array {
		$stored = self::read_list( self::ENVELOPES );

		if ( 'POST' === $method && preg_match( '#^sites/([^/]+)/verify-identifier$#', $path, $match ) ) {
			return self::answer_check_in( $match[1], (string) $args['body'] );
		}

		if ( 'POST' === $method && 'sites' === rtrim( $path, '/' ) ) {
			$envelope          = json_decode( (string) $args['body'], true );
			self::$envelopes[] = $envelope;

			if ( self::$refuse_envelopes ) {
				return self::response( self::$refuse_envelopes, array( 'message' => 'no' ) );
			}

			$is_whole = null === self::$keeps_metadata;

			if ( ! $is_whole ) {
				$envelope['metaData'] = array_intersect_key( $envelope['metaData'], array_flip( self::$keeps_metadata ) );
			}

			$stored[ (string) $envelope['secretId'] ] = $envelope;
			self::write( self::ENVELOPES, $stored );

			return self::response( 201, array( 'success' => true ) + ( $is_whole ? array() : array( 'metaDataKept' => self::$keeps_metadata ) ) );
		}

		if ( 'DELETE' === $method && preg_match( '#^sites/([^/]+)/?$#', $path, $match ) ) {
			unset( $stored[ $match[1] ] );
			self::write( self::ENVELOPES, $stored );
		}

		return self::response( 200, array( 'success' => true ) );
	}

	/**
	 * Counts one held login for a secret ID, with the service's rules for the body:
	 * 422 for a body it does not take, 404 for a secret ID it does not know, and
	 * 204 otherwise, whether a login was held or not.
	 *
	 * @param string $secret_id Secret ID.
	 * @param string $raw       Request body.
	 *
	 * @return array
	 */
	private static function answer_check_in( string $secret_id, string $raw ): array {
		$body   = json_decode( $raw, true );
		$body   = is_array( $body ) ? $body : array();
		$errors = array();
		$filled = static function ( $value ) {
			return is_string( $value ) && '' !== trim( $value );
		};

		if ( ! isset( $body['timestamp'] ) || ! is_int( $body['timestamp'] ) ) {
			$errors[] = 'timestamp';
		}

		if ( ! isset( $body['user_agent'] ) || ! $filled( $body['user_agent'] ) || mb_strlen( $body['user_agent'] ) > 255 ) {
			$errors[] = 'user_agent';
		}

		if ( ! empty( $body['user_ip'] ) && false === filter_var( $body['user_ip'], FILTER_VALIDATE_IP ) ) {
			$errors[] = 'user_ip';
		}

		if ( ! isset( $body['site_url'] ) || ! $filled( $body['site_url'] ) ) {
			$errors[] = 'site_url';
		}

		$is_run = isset( $body['kind'] ) && 'agent_run' === $body['kind'];

		if ( $is_run && ( ! isset( $body['run'] ) || ! is_string( $body['run'] ) || ! preg_match( '/^[0-9a-f]{64}$/D', $body['run'] ) ) ) {
			$errors[] = 'run';
		}

		$fails  = (int) self::read( self::CHECKIN_FAILS );
		$code   = $is_run ? (string) self::read( self::CHECKIN_REFUSED ) : '';
		$status = 204;

		if ( $fails ) {
			$status = $fails;
		} elseif ( $errors ) {
			$status = 422;
		} elseif ( '' !== $code ) {
			$status = 409;
		} elseif ( ! array_key_exists( $secret_id, self::read_list( self::ENVELOPES ) ) ) {
			$status = 404;
		} else {
			$holds = self::read_list( self::HOLDS );
			$held  = array_search( $secret_id, $holds, true );

			if ( false !== $held ) {
				unset( $holds[ $held ] );
				self::write( self::HOLDS, array_values( $holds ) );
				self::write( self::LOGINS, array_merge( self::read_list( self::LOGINS ), array( $secret_id ) ) );
			}
		}

		$checkins   = self::read_list( self::CHECKINS );
		$checkins[] = array(
			'secret_id' => $secret_id,
			'body'      => $body,
			'status'    => $status,
			'errors'    => $errors,
		);
		self::write( self::CHECKINS, $checkins );

		if ( 409 === $status ) {
			return self::response(
				$status,
				array(
					'error'   => 'Try again.',
					'message' => 'Try again.',
					'code'    => $code,
					'errors'  => array( 'secretId' => array( 'Try again.' ) ),
				)
			);
		}

		return self::response( $status, 204 === $status ? '' : array( 'errors' => $errors ) );
	}

	/**
	 * An HTTP response.
	 *
	 * @param int          $status HTTP status.
	 * @param array|string $body   Body.
	 *
	 * @return array
	 */
	public static function response( int $status, $body ): array {
		return array(
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => is_array( $body ) ? (string) wp_json_encode( $body ) : $body,
			'response' => array(
				'code'    => $status,
				'message' => (string) get_status_header_desc( $status ),
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
