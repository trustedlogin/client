<?php
/**
 * Operations registry.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Logging;
use WP_Error;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Holds the operations agents can call in one namespace. Vendors describe
 * their plugin in the setting `agent/can_read`, and add operations of their
 * own through the registrar passed to
 * `trustedlogin/{ns}/agent/register_operations`.
 */
final class Registry {

	const MAX_DEADLINE = 15;

	/**
	 * The most bytes a result can have. The Connector takes less than 1 MB
	 * (1048576 bytes) for the whole answer.
	 */
	const MAX_OUTPUT_BYTES = 1000000;

	/**
	 * Parts of names of credentials, without hyphens and underscores.
	 */
	const CREDENTIAL_NAMES = array( 'password', 'pwd', 'secret', 'token', 'apikey', 'privatekey', 'licensekey' );

	/**
	 * What a vendor can give an operation. Other names are refused: a later
	 * version can add one that changes what the customer allows, and this one
	 * may not register such an operation as if the name were not there.
	 */
	const ARGUMENTS = array( 'label', 'description', 'input_schema', 'output_schema', 'permission', 'execute', 'deadline_seconds', 'max_output_bytes', 'sensitive', 'warning' );

	/**
	 * Names that calls use for something else.
	 */
	const RESERVED = array( 'end', 'check' );

	/**
	 * Who made an operation: the SDK, the SDK from what the vendor described, or the vendor.
	 */
	const OF_SDK    = 'sdk';
	const DESCRIBED = 'described';
	const OF_VENDOR = 'vendor';

	const TYPES = array( 'string', 'integer', 'number', 'boolean', 'null', 'array', 'object' );

	/**
	 * Schema keywords that hold text for people. Their text can be translated.
	 */
	const TEXT_KEYWORDS = array( 'title', 'description', 'x-tl-not-secret-reason' );

	/**
	 * Namespace.
	 *
	 * @var string
	 */
	private $ns;

	/**
	 * Operations by name.
	 *
	 * @var array
	 */
	private $operations = array();

	/**
	 * Registration errors by name.
	 *
	 * @var WP_Error[]
	 */
	private $errors = array();

	/**
	 * Whether the registration hook has fired.
	 *
	 * @var bool
	 */
	private $loaded = false;

	/**
	 * Built-in operations.
	 *
	 * @var Builtins
	 */
	private $builtins;

	/**
	 * Logging.
	 *
	 * @var Logging|null
	 */
	private $logging;

	/**
	 * Versions of the vendor's code.
	 *
	 * @var Implementation
	 */
	private $implementation;

	/**
	 * Constructor.
	 *
	 * @param string       $ns       Namespace.
	 * @param Builtins     $builtins Built-in operations.
	 * @param Logging|null $logging  Logging.
	 */
	public function __construct( string $ns, Builtins $builtins, ?Logging $logging = null ) {
		$this->ns       = $ns;
		$this->builtins = $builtins;
		$this->logging  = $logging;

		$this->implementation = new Implementation();
	}

	/**
	 * Fires the registration hook once per request.
	 *
	 * @return void
	 */
	public function load(): void {
		if ( $this->loaded ) {
			return;
		}

		$this->loaded = true;

		$all_builtins = $this->builtins->definitions();

		/**
		 * Filters which built-in operations are offered. Only a subset of the
		 * names passed in is used; other names are ignored.
		 *
		 * @since 1.13.0
		 *
		 * @param string[] $names Built-in operation names.
		 */
		$kept = apply_filters( 'trustedlogin/' . $this->ns . '/agent/builtin_operations', array_keys( $all_builtins ) );
		$kept = is_array( $kept ) ? array_values( array_intersect( array_keys( $all_builtins ), $kept ) ) : array();

		foreach ( $kept as $name ) {
			$this->register( $name, $all_builtins[ $name ], true );
		}

		$this->run_vendor_code(
			'agent/can_read',
			function () {
				/**
				 * Filters what agents can read of the vendor's plugins. Each
				 * plugin of this namespace adds its setting `agent/can_read`
				 * here, at priority 5.
				 *
				 * @since 1.13.0
				 *
				 * @param array $can_read Entries by name, see docs/agent-access.md.
				 */
				$described = apply_filters( 'trustedlogin/' . $this->ns . '/agent/can_read', array() );

				foreach ( is_array( $described ) ? $described : array() as $name => $args ) {
					$this->describe( (string) $name, $args );
				}
			}
		);

		$this->run_vendor_code(
			'agent/register_operations',
			function () {
				/**
				 * Registers vendor operations for agents.
				 *
				 * Two plugins of one vendor can each bring a copy of the SDK with its
				 * own PHP prefix, and either can call this hook. So do not name a class
				 * of the SDK as the type of `$registrar`, or of `$grant` in the
				 * callables of an operation.
				 *
				 * The SDK refuses output fields named like credentials, and withholds
				 * any result that holds this site's database password or salts. It
				 * cannot recognize other secrets: an operation must not return API
				 * keys, license keys, tokens, passwords or personal data. Everything
				 * an operation returns goes to the vendor and the AI service it uses.
				 *
				 * @since 1.13.0
				 *
				 * @param Registrar $registrar Call `add()`.
				 */
				do_action( 'trustedlogin/' . $this->ns . '/agent/register_operations', new Registrar( $this ) );
			}
		);
	}

	/**
	 * Runs code of the vendor. It runs on every REST request and on the Grant
	 * page, so an error in it must not stop them.
	 *
	 * @param string   $hook Name of the hook, for the log.
	 * @param callable $run  What to run.
	 *
	 * @return void
	 */
	private function run_vendor_code( string $hook, callable $run ): void {
		$running = count( $GLOBALS['wp_current_filter'] ?? array() );

		try {
			call_user_func( $run );
		} catch ( \Throwable $e ) {
			array_splice( $GLOBALS['wp_current_filter'], $running );

			if ( $this->logging ) {
				$this->logging->log( 'A callback of ' . $hook . ' stopped, so some agent actions can be missing: ' . $e->getMessage(), __METHOD__, 'error' );
			}
		}
	}

	/**
	 * Adds an operation.
	 *
	 * @param string $name    Name.
	 * @param array  $args    Arguments.
	 * @param bool   $builtin Whether the SDK registers it.
	 *
	 * @return true|WP_Error
	 */
	public function register( string $name, array $args, bool $builtin = false ) {
		return $this->add( $name, $args, $builtin ? self::OF_SDK : self::OF_VENDOR );
	}

	/**
	 * Adds an operation of the SDK or the vendor.
	 *
	 * @param string $name   Name.
	 * @param array  $args   Arguments.
	 * @param string $origin Who made it.
	 *
	 * @return true|WP_Error
	 */
	private function add( string $name, array $args, string $origin ) {
		$result = $this->validate( $name, $args, $origin );

		if ( is_wp_error( $result ) ) {
			return self::OF_SDK === $origin ? $this->keep_error( $name, $result ) : $this->refuse( $name, $result );
		}

		$code = self::OF_VENDOR === $origin ? array( $result['permission'], $result['execute'] ) : $result['vendor_code'];

		$result['name']            = $name;
		$result['origin']          = $origin;
		$result['has_vendor_code'] = (bool) $code;
		$result['hash']            = self::hash( $name, $result['input_schema'], $result['output_schema'], $result['sensitive'], trim( $this->implementation->version( $code ) . ' ' . $result['selection'] ) );
		$this->operations[ $name ] = $result;

		return true;
	}

	/**
	 * Adds what the vendor described in one entry of `agent/can_read`.
	 *
	 * @param string $name Name of the entry.
	 * @param mixed  $args What it has.
	 *
	 * @return true|WP_Error
	 */
	public function describe( string $name, $args ) {
		try {
			$definitions = Description::definitions( $name, $args );
		} catch ( \InvalidArgumentException $e ) {
			return $this->refuse( $name, new WP_Error( 'invalid_description', $e->getMessage() ) );
		}

		foreach ( $definitions as $key => $definition ) {
			$added = $this->add( (string) $key, $definition, self::DESCRIBED );

			if ( is_wp_error( $added ) ) {
				return $added;
			}
		}

		return true;
	}

	/**
	 * Refuses a vendor's operation and says so to its developer.
	 *
	 * @param string   $name  Name.
	 * @param WP_Error $error Error.
	 *
	 * @return WP_Error
	 */
	private function refuse( string $name, WP_Error $error ): WP_Error {
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( __CLASS__ . '::register', esc_html( $name . ': ' . $error->get_error_message() ), '1.13.0' );
		}

		return $this->keep_error( $name, $error );
	}

	/**
	 * Keeps a registration error.
	 *
	 * @param string   $name  Name.
	 * @param WP_Error $error Error.
	 *
	 * @return WP_Error
	 */
	private function keep_error( string $name, WP_Error $error ): WP_Error {
		$this->errors[ $name ] = $error;

		return $error;
	}

	/**
	 * Validates registration arguments and fills defaults.
	 *
	 * @param string $name   Name.
	 * @param array  $args   Arguments.
	 * @param string $origin Who made it.
	 *
	 * @return array|WP_Error
	 */
	private function validate( string $name, array $args, string $origin ) {
		// The Connector refuses the whole grant when it holds a name that starts
		// with a hyphen or that PHP reads as a number.
		if ( ! preg_match( '/^(?=.*[a-z])[a-z0-9][a-z0-9-]{0,63}$/D', $name ) ) {
			return new WP_Error( 'invalid_name', 'Operation names are 1 to 64 characters of a-z, 0-9 and -. They start with a letter or a digit and hold at least one letter.' );
		}

		if ( self::OF_SDK !== $origin && ( in_array( $name, self::RESERVED, true ) || 0 === strpos( $name, 'tl-' ) ) ) {
			return new WP_Error( 'reserved_name', 'This operation name is reserved.' );
		}

		$unknown = self::OF_VENDOR === $origin ? array_diff( array_keys( $args ), self::ARGUMENTS ) : array();

		if ( $unknown ) {
			return new WP_Error( 'unknown_argument', sprintf( 'An operation has no use for `%s`. It can have: %s.', implode( '`, `', $unknown ), implode( ', ', self::ARGUMENTS ) ) );
		}

		if ( isset( $this->operations[ $name ] ) ) {
			return new WP_Error( 'duplicate_name', 'An operation with this name is already registered.' );
		}

		$args = wp_parse_args(
			$args,
			array(
				'label'            => '',
				'description'      => '',
				'input_schema'     => array(),
				'output_schema'    => array(),
				'permission'       => null,
				'execute'          => null,
				'deadline_seconds' => 10,
				'max_output_bytes' => 65536,
				'sensitive'        => true,
				'warning'          => '',
				// What it reads, by the names in the database: `of` is the type of the objects, and `fields` has a text for each name.
				'reads'            => array(),
				// Tells apart two lists of names that read the same with a dot between them, see Fields::selection().
				'selection'        => '',
				// Functions of the vendor that an operation of the SDK calls.
				'vendor_code'      => array(),
				// Says how much it finds on this site now.
				'finds'            => null,
				// The warnings of the SDK say what the Grant page says once above all of them.
				'has_own_warning'  => self::OF_VENDOR === $origin,
			)
		);

		if ( '' === (string) $args['label'] ) {
			return new WP_Error( 'missing_label', 'Operations need a label.' );
		}

		if ( ! is_callable( $args['permission'] ) || ! is_callable( $args['execute'] ) ) {
			return new WP_Error( 'missing_callable', 'Operations need permission and execute callables.' );
		}

		if ( ! is_array( $args['input_schema'] ) || ( array() !== $args['input_schema'] && 'object' !== ( $args['input_schema']['type'] ?? '' ) ) ) {
			return new WP_Error( 'invalid_input_schema', 'The input schema must describe an object.' );
		}

		if ( ! is_array( $args['output_schema'] ) || 'object' !== ( $args['output_schema']['type'] ?? '' ) ) {
			return new WP_Error( 'invalid_output_schema', 'The output schema must describe an object.' );
		}

		$schema_error = self::check_output_schema( $args['output_schema'], 'output' );

		if ( $schema_error ) {
			return new WP_Error( 'invalid_output_schema', $schema_error );
		}

		$deadline = (int) $args['deadline_seconds'];

		if ( $deadline < 1 || $deadline > self::MAX_DEADLINE ) {
			return new WP_Error( 'invalid_deadline', 'deadline_seconds must be between 1 and 15.' );
		}

		$args['deadline_seconds'] = $deadline;
		$args['max_output_bytes'] = max( 1, min( self::MAX_OUTPUT_BYTES, (int) $args['max_output_bytes'] ) );
		// Only the SDK can say that its own operation is not. Nobody checked the vendor's.
		$args['sensitive'] = self::OF_SDK !== $origin || (bool) $args['sensitive'];

		return $args;
	}

	/**
	 * Checks that the schema names everything the output can hold: each part
	 * has a type, each object closes its properties and each array describes
	 * its items. No property is named like a credential unless marked as not
	 * secret with a reason.
	 *
	 * @param array  $schema Schema.
	 * @param string $path   Path for messages.
	 *
	 * @return string Empty when valid.
	 */
	private static function check_output_schema( array $schema, string $path ): string {
		$types = (array) ( $schema['type'] ?? array() );

		if ( ! $types || array_diff( $types, self::TYPES ) ) {
			return sprintf( '%s needs a type: %s.', $path, implode( ', ', self::TYPES ) );
		}

		foreach ( array( 'anyOf', 'oneOf', 'allOf', 'patternProperties' ) as $keyword ) {
			if ( isset( $schema[ $keyword ] ) ) {
				return sprintf( '%s can\'t use %s. Name every field it can hold.', $path, $keyword );
			}
		}

		if ( in_array( 'object', $types, true ) ) {
			if ( ! array_key_exists( 'additionalProperties', $schema ) || false !== $schema['additionalProperties'] ) {
				return sprintf( '%s must set additionalProperties to false.', $path );
			}

			foreach ( (array) ( $schema['properties'] ?? array() ) as $prop => $prop_schema ) {
				if ( ! is_array( $prop_schema ) ) {
					return sprintf( '%s.%s is not a schema.', $path, $prop );
				}

				$lower = str_replace( array( '_', '-' ), '', strtolower( (string) $prop ) );
				foreach ( self::CREDENTIAL_NAMES as $credential ) {
					if ( false !== strpos( $lower, $credential ) ) {
						$marked = ! empty( $prop_schema['x-tl-not-secret'] ) && is_string( $prop_schema['x-tl-not-secret-reason'] ?? null ) && '' !== trim( $prop_schema['x-tl-not-secret-reason'] );
						if ( ! $marked ) {
							return sprintf( '%s.%s is named like a credential. Mark it with x-tl-not-secret and x-tl-not-secret-reason if it holds no secret.', $path, $prop );
						}
					}
				}

				$error = self::check_output_schema( $prop_schema, $path . '.' . $prop );
				if ( $error ) {
					return $error;
				}
			}
		}

		if ( in_array( 'array', $types, true ) ) {
			if ( ! isset( $schema['items'] ) || ! is_array( $schema['items'] ) ) {
				return sprintf( '%s must describe its items.', $path );
			}

			return self::check_output_schema( $schema['items'], $path . '[]' );
		}

		return '';
	}

	/**
	 * Hash of an operation's identity: SHA-256 of canonical JSON of name,
	 * schemas, whether it is sensitive, and the version of the vendor's code
	 * that it runs. The customer allowed that. Text for
	 * people is left out: the grant is made in the language of the person who
	 * allows it, and a call is checked in the language of the site.
	 *
	 * @param string $name         Name.
	 * @param array  $input        Input schema.
	 * @param array  $output       Output schema.
	 * @param bool   $is_sensitive Whether it is sensitive.
	 * @param string $version      Version of the vendor's code that it runs, see {@see Implementation}, and what
	 *                             {@see Fields::selection()} adds. Empty for none.
	 *
	 * @return string
	 */
	public static function hash( string $name, array $input, array $output, bool $is_sensitive = false, string $version = '' ): string {
		$doc                = new \stdClass();
		$doc->code          = $version;
		$doc->input_schema  = Codec::schema_value( $input, self::TEXT_KEYWORDS );
		$doc->name          = $name;
		$doc->output_schema = Codec::schema_value( $output, self::TEXT_KEYWORDS );
		$doc->sensitive     = $is_sensitive;

		return hash( 'sha256', Codec::canonical_json( $doc ) );
	}

	/**
	 * A registered operation.
	 *
	 * @param string $name Name.
	 *
	 * @return array|null
	 */
	public function get( string $name ): ?array {
		$this->load();

		return $this->operations[ $name ] ?? null;
	}

	/**
	 * All registered operations.
	 *
	 * @return array
	 */
	public function all(): array {
		$this->load();

		return $this->operations;
	}

	/**
	 * Registration errors by name.
	 *
	 * @return WP_Error[]
	 */
	public function errors(): array {
		$this->load();

		return $this->errors;
	}

	/**
	 * Validates input against an operation's schema and returns it with
	 * defaults filled, undeclared fields removed and every value in the type
	 * the schema gives it. The validation also accepts `"false"` for a boolean.
	 *
	 * @param array $op    Operation.
	 * @param mixed $input Decoded input (an array from a JSON object).
	 *
	 * @return array|WP_Error
	 */
	public static function prepare_input( array $op, $input ) {
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'invalid_input', 'Input must be an object.' );
		}

		$schema = $op['input_schema'];

		if ( array() === $schema ) {
			return array();
		}

		foreach ( (array) ( $schema['properties'] ?? array() ) as $prop => $prop_schema ) {
			if ( ! array_key_exists( $prop, $input ) && is_array( $prop_schema ) && array_key_exists( 'default', $prop_schema ) ) {
				$input[ $prop ] = $prop_schema['default'];
			}
		}

		$valid = rest_validate_value_from_schema( $input, $schema, 'input' );

		if ( is_wp_error( $valid ) ) {
			return new WP_Error( 'invalid_input', $valid->get_error_message() );
		}

		$input = rest_sanitize_value_from_schema( $input, $schema, 'input' );

		if ( is_wp_error( $input ) ) {
			return new WP_Error( 'invalid_input', $input->get_error_message() );
		}

		return self::prune( $input, $schema );
	}

	/**
	 * Validates, prunes, encodes and size-checks an operation result.
	 *
	 * @param array $op     Operation.
	 * @param mixed $result Result.
	 *
	 * @return array|WP_Error { value: array, json: string }
	 */
	public static function prepare_output( array $op, $result ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! is_array( $result ) ) {
			return new WP_Error( 'invalid_output', 'The operation did not return an object.' );
		}

		$valid = rest_validate_value_from_schema( $result, $op['output_schema'], 'output' );

		if ( is_wp_error( $valid ) ) {
			return new WP_Error( 'invalid_output', 'The operation output does not match its schema.' );
		}

		$value = self::prune( $result, $op['output_schema'] );

		if ( self::holds_secret( $value, Secrets::forms( Secrets::for_results() ) ) ) {
			return new WP_Error( 'withheld_secret', 'The operation output contains a secret of this site.' );
		}

		$value = self::objectify( $value, $op['output_schema'] );

		$json = wp_json_encode( $value );

		if ( ! is_string( $json ) ) {
			return new WP_Error( 'invalid_output', 'The operation output cannot be JSON.' );
		}

		// The size as the REST server sends it: with slashes and letters outside a to z escaped.
		if ( strlen( $json ) > (int) $op['max_output_bytes'] ) {
			return new WP_Error( 'output_too_large', 'The operation output is larger than its size cap.' );
		}

		return array(
			'value' => $value,
			'json'  => Codec::canonical_json( $value ),
		);
	}

	/**
	 * Whether any string, number or key in a value contains one of the secrets.
	 *
	 * @param mixed    $value   Value.
	 * @param string[] $secrets Secrets.
	 *
	 * @return bool
	 */
	private static function holds_secret( $value, array $secrets ): bool {
		if ( ! $secrets ) {
			return false;
		}

		// A password of digits is also one when a plugin stored it as a number.
		if ( is_string( $value ) || is_int( $value ) || is_float( $value ) ) {
			foreach ( $secrets as $secret ) {
				if ( false !== strpos( (string) $value, $secret ) ) {
					return true;
				}
			}
			return false;
		}

		if ( is_array( $value ) || is_object( $value ) ) {
			foreach ( (array) $value as $key => $item ) {
				if ( self::holds_secret( (string) $key, $secrets ) || self::holds_secret( $item, $secrets ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Keeps only declared properties at every level.
	 *
	 * @param mixed $value  Value.
	 * @param array $schema Schema.
	 *
	 * @return mixed
	 */
	public static function prune( $value, array $schema ) {
		$types = (array) ( $schema['type'] ?? array() );

		if ( is_array( $value ) && in_array( 'object', $types, true ) && ! Codec::is_list( $value ) || ( is_array( $value ) && array() === $value && in_array( 'object', $types, true ) ) ) {
			$out = array();
			foreach ( (array) ( $schema['properties'] ?? array() ) as $prop => $prop_schema ) {
				if ( array_key_exists( $prop, $value ) ) {
					$out[ $prop ] = self::prune( $value[ $prop ], (array) $prop_schema );
				}
			}
			return $out;
		}

		if ( is_array( $value ) && in_array( 'array', $types, true ) ) {
			$items = isset( $schema['items'] ) && is_array( $schema['items'] ) ? $schema['items'] : array();
			$out   = array();
			foreach ( array_values( $value ) as $item ) {
				$out[] = $items ? self::prune( $item, $items ) : $item;
			}
			return $out;
		}

		return $value;
	}

	/**
	 * Turns arrays that the schema says are objects into stdClass, so an
	 * empty object encodes as `{}`.
	 *
	 * @param mixed $value  Value.
	 * @param array $schema Schema.
	 *
	 * @return mixed
	 */
	private static function objectify( $value, array $schema ) {
		$types = (array) ( $schema['type'] ?? array() );

		if ( is_array( $value ) && in_array( 'object', $types, true ) && ( ! Codec::is_list( $value ) || array() === $value ) ) {
			$out = new \stdClass();
			foreach ( $value as $prop => $item ) {
				$out->{$prop} = self::objectify( $item, (array) ( $schema['properties'][ $prop ] ?? array() ) );
			}
			return $out;
		}

		if ( is_array( $value ) && in_array( 'array', $types, true ) ) {
			$items = isset( $schema['items'] ) && is_array( $schema['items'] ) ? $schema['items'] : array();
			return array_map(
				function ( $item ) use ( $items ) {
					return self::objectify( $item, $items );
				},
				$value
			);
		}

		return $value;
	}
}
