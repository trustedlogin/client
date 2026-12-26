<?php
/**
 * The values a vendor listed.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the settings, or the fields of an object, that the vendor listed.
 *
 * Only a value on the list leaves the site. Each value goes through the
 * {@see LogCleaner}, and one inside it that is named like a credential is
 * replaced. The names are an `enum` in the output schema, so they are part of
 * the operation's hash: with a longer list, the customer has to allow it again.
 */
final class Fields {

	const MAX_NAMES = 300;

	/**
	 * Names in the description of an operation.
	 */
	const IN_SUMMARY = 30;

	/**
	 * Bytes of all values, as JSON.
	 */
	const OUTPUT_LIMIT = 200000;

	/**
	 * Seconds to clean the values in.
	 */
	const TIME_LIMIT = 5;

	/**
	 * Levels of arrays that are read.
	 */
	const MAX_DEPTH = 12;

	/**
	 * Names of other values that are given back.
	 */
	const MAX_NOT_SHOWN = 200;

	/**
	 * The list, with an array of the same kind below each name whose value is
	 * read in part, and null below each that is read whole.
	 *
	 * @var array
	 */
	private $names;

	/**
	 * Cleaner.
	 *
	 * @var LogCleaner
	 */
	private $cleaner;

	/**
	 * What the customer reads for a name, by the whole name.
	 *
	 * @var array<string, string>
	 */
	private $labels = array();

	/**
	 * When to stop.
	 *
	 * @var float
	 */
	private $stop_at;

	/**
	 * Constructor.
	 *
	 * @param array $names `array( 'currency', 'cache' => 'Caching', 'options' => array( 'columns' => 'Columns' ) )`.
	 *
	 * @throws \InvalidArgumentException When the list is not of that kind.
	 */
	public function __construct( array $names ) {
		$this->names = $this->normalize( $names );
		$count       = count( $this->flat() );

		if ( $count > self::MAX_NAMES ) {
			throw new \InvalidArgumentException( sprintf( 'It lists %d names. At most %d are possible.', (int) $count, (int) self::MAX_NAMES ) );
		}
	}

	/**
	 * Checks the list, and sets the texts for the customer aside.
	 *
	 * @param array  $names  List.
	 * @param string $before Names above it.
	 *
	 * @throws \InvalidArgumentException When it is wrong.
	 *
	 * @return array
	 */
	private function normalize( array $names, string $before = '' ): array {
		$out = array();

		foreach ( $names as $name => $inner ) {
			if ( is_int( $name ) && ( is_string( $inner ) || is_int( $inner ) ) && '' !== (string) $inner ) {
				$out[ (string) $inner ] = null;
			} elseif ( '' !== $name && is_array( $inner ) && $inner ) {
				$out[ (string) $name ] = $this->normalize( $inner, $before . $name . '.' );
			} elseif ( '' !== $name && is_string( $inner ) && '' !== trim( $inner ) ) {
				$out[ (string) $name ]           = null;
				$this->labels[ $before . $name ] = $inner;
			} else {
				throw new \InvalidArgumentException( 'Fields are names, names with a text for the customer, or names with a list of the keys to read.' );
			}
		}

		if ( ! $out ) {
			throw new \InvalidArgumentException( 'It needs a list of the fields to read.' );
		}

		return $out;
	}

	/**
	 * The names at the first level.
	 *
	 * @return string[]
	 */
	public function names(): array {
		return array_map( 'strval', array_keys( $this->names ) );
	}

	/**
	 * Every name that can be in the output, such as `options.cache`.
	 *
	 * @param array|null $names  Part of the list.
	 * @param string     $before Names above it.
	 *
	 * @return string[]
	 */
	public function flat( ?array $names = null, string $before = '' ): array {
		$out = array();

		foreach ( $names ?? $this->names as $name => $inner ) {
			$out = array_merge( $out, null === $inner ? array( $before . $name ) : $this->flat( $inner, $before . $name . '.' ) );
		}

		return $out;
	}

	/**
	 * What tells this list from another one with the same {@see self::flat()}:
	 * `acme.note` can be one option, or the key `note` of the option `acme`.
	 *
	 * @return string Empty when no name has a dot in it.
	 */
	public function selection(): string {
		return self::has_dot( $this->names ) ? (string) wp_json_encode( $this->names ) : '';
	}

	/**
	 * Whether a name in a part of the list has a dot in it.
	 *
	 * @param array $names Part of the list.
	 *
	 * @return bool
	 */
	private static function has_dot( array $names ): bool {
		foreach ( $names as $name => $inner ) {
			if ( false !== strpos( (string) $name, '.' ) || ( $inner && self::has_dot( $inner ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether only some keys are read of one of the names.
	 *
	 * @return bool
	 */
	public function has_parts(): bool {
		return (bool) array_filter( $this->names );
	}

	/**
	 * The names as they are in the database, each with the vendor's text for it.
	 *
	 * @return array<string, string> The text is empty when the vendor gave none.
	 */
	public function texts(): array {
		$texts = array();

		foreach ( $this->flat() as $name ) {
			$texts[ $name ] = $this->labels[ $name ] ?? '';
		}

		return $texts;
	}

	/**
	 * The names in words.
	 *
	 * @return string[]
	 */
	private function in_words(): array {
		$names = array();

		foreach ( $this->flat() as $name ) {
			$names[] = $this->labels[ $name ] ?? $name;
		}

		return $names;
	}

	/**
	 * The names in words, for the description of an operation.
	 *
	 * @return string
	 */
	public function summary(): string {
		$names = $this->in_words();
		$shown = implode( ', ', array_slice( $names, 0, self::IN_SUMMARY ) );
		$more  = count( $names ) - self::IN_SUMMARY;

		/* translators: 1: names of settings. 2: how many more there are. */
		return $more > 0 ? sprintf( __( '%1$s and %2$d more', 'trustedlogin' ), $shown, $more ) : $shown;
	}

	/**
	 * Properties of the output schema.
	 *
	 * @return array
	 */
	public function schema(): array {
		return array(
			'fields'    => array(
				'type'  => 'array',
				'items' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array(
						'name'  => array(
							'type' => 'string',
							'enum' => $this->flat(),
						),
						// The vendor's text for it, when there is one.
						'label' => array( 'type' => 'string' ),
						// Null when it is not set.
						'value' => array( 'type' => array( 'string', 'integer', 'number', 'boolean', 'null' ) ),
						// For a list or an object, in place of `value`.
						'json'  => array( 'type' => 'string' ),
					),
				),
			),
			// Other names in the values that are read in part.
			'not_shown' => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'truncated' => array( 'type' => 'boolean' ),
		);
	}

	/**
	 * Reads the values.
	 *
	 * @param callable $get         ( string $name ): mixed. Null when it is not set.
	 * @param bool     $is_settings Whether they are settings. An option that holds many settings gives only their
	 *                              names when the vendor did not list the ones to read.
	 * @param float    $seconds     Time to clean them in.
	 *
	 * @return array{fields: array, not_shown: string[], truncated: bool}
	 */
	public function read( callable $get, bool $is_settings = false, float $seconds = self::TIME_LIMIT ): array {
		$this->cleaner = LogCleaner::for_site();
		$this->stop_at = microtime( true ) + $seconds;

		$result = array(
			'fields'    => array(),
			'not_shown' => array(),
			'truncated' => false,
		);
		$bytes  = 0;

		foreach ( $this->names as $name => $inner ) {
			$value = call_user_func( $get, (string) $name );

			if ( $is_settings && null === $inner && self::has_names( self::to_array( $value ) ) ) {
				$inner = array();
			}

			$this->pick( (string) $name, (string) $name, $value, $inner, SecretName::NO, $result, $bytes );
		}

		return $result;
	}

	/**
	 * Whether an array holds values by name, and is no list.
	 *
	 * @param array $values Array.
	 *
	 * @return bool
	 */
	private static function has_names( array $values ): bool {
		return (bool) array_filter( array_keys( $values ), 'is_string' );
	}

	/**
	 * Adds a value, or the listed parts of it, to the result.
	 *
	 * @param string     $name   Name, with the names above it.
	 * @param string     $own    Name alone. It can have dots in it.
	 * @param mixed      $value  Value.
	 * @param array|null $inner  The parts to read. Null for all of it.
	 * @param int        $grade  How sure it is that the value around it is a credential.
	 * @param array      $result Result.
	 * @param int        $bytes  Its size.
	 *
	 * @return void
	 */
	private function pick( string $name, string $own, $value, ?array $inner, int $grade, array &$result, int &$bytes ): void {
		$grade = max( SecretName::grade( $own ), SecretName::is_about( $own ) ? SecretName::NO : $grade );

		if ( null !== $inner ) {
			$value = self::to_array( $value );

			foreach ( $inner as $key => $part ) {
				$this->pick( $name . '.' . $key, (string) $key, $value[ $key ] ?? null, $part, $grade, $result, $bytes );
			}

			foreach ( array_keys( array_diff_key( $value, $inner ) ) as $key ) {
				if ( count( $result['not_shown'] ) >= self::MAX_NOT_SHOWN ) {
					$result['truncated'] = true;
					break;
				}

				$result['not_shown'][] = $name . '.' . $this->key( (string) $key );
			}

			return;
		}

		$array = is_scalar( $value ) && ! is_string( $value ) ? array() : self::to_array( $value );
		$field = array( 'name' => $name ) + ( isset( $this->labels[ $name ] ) ? array( 'label' => $this->labels[ $name ] ) : array() );

		try {
			$field += $array
				? array( 'json' => (string) wp_json_encode( $this->clean( $grade, $array, 0 ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) )
				: array( 'value' => is_scalar( $value ) ? $this->clean( $grade, $value, 0 ) : null );
		} catch ( \OverflowException $e ) {
			$result['truncated'] = true;
			return;
		}

		$more = strlen( (string) wp_json_encode( $field ) ) + 1;

		if ( $bytes + $more > self::OUTPUT_LIMIT ) {
			$result['truncated'] = true;
			return;
		}

		$bytes             += $more;
		$result['fields'][] = $field;
	}

	/**
	 * The parts of a value. Many plugins store settings as JSON.
	 *
	 * @param mixed $value Value.
	 *
	 * @return array Empty when it has none.
	 */
	private static function to_array( $value ): array {
		if ( is_string( $value ) && preg_match( '/^\s*+[\[{]/', $value ) ) {
			$value = json_decode( $value, true );
		}

		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}

		return is_array( $value ) ? $value : array();
	}

	/**
	 * Cleans a value and everything in it.
	 *
	 * @param int   $grade How sure it is that it is a credential.
	 * @param mixed $value Value.
	 * @param int   $depth Arrays around it.
	 *
	 * @throws \OverflowException When the time is up.
	 *
	 * @return mixed
	 */
	private function clean( int $grade, $value, int $depth ) {
		if ( microtime( true ) >= $this->stop_at ) {
			throw new \OverflowException( 'The time is up.' );
		}

		if ( null === $value || is_bool( $value ) ) {
			return $value;
		}

		// JSON has no INF and no NAN.
		if ( is_float( $value ) && ! is_finite( $value ) ) {
			return null;
		}

		if ( ! is_scalar( $value ) ) {
			$array = self::to_array( $value );

			if ( ( SecretName::YES === $grade && $array ) || $depth >= self::MAX_DEPTH ) {
				return '[redacted]';
			}

			$out  = array();
			$pair = self::is_pair_of_a_credential( $array );

			foreach ( $array as $key => $part ) {
				$shown  = is_int( $key ) ? $key : $this->key( $key );
				$number = 2;

				while ( ! is_int( $key ) && isset( $out[ $shown ] ) ) {
					$shown = $this->key( $key ) . ' ' . $number;
					++$number;
				}

				$own           = $pair && preg_match( '/(?:value|val|content|data|default)$/iD', (string) $key ) ? SecretName::YES : SecretName::grade( (string) $key );
				$out[ $shown ] = $this->clean( SecretName::is_about( (string) $key ) ? $own : max( $own, $grade ), $part, $depth + 1 );
			}

			return $out;
		}

		$text = (string) $value;

		if ( ! SecretName::shows( $grade, $text ) ) {
			return '[redacted]';
		}

		// A longer number can be a phone number or a card.
		if ( ! is_string( $value ) && strlen( $text ) < 11 ) {
			return $value;
		}

		if ( is_string( $value ) ) {
			$array = self::to_array( $value );

			if ( $array ) {
				return $this->clean( $grade, $array, $depth );
			}
		}

		return $this->cleaner->field( $text ) ?? '[redacted]';
	}

	/**
	 * Whether an array holds the name of a credential in one key and its value
	 * in another, as in `array( 'name' => 'X-Api-Key', 'value' => '...' )`.
	 *
	 * @param array $values Array.
	 *
	 * @return bool
	 */
	private static function is_pair_of_a_credential( array $values ): bool {
		foreach ( $values as $key => $value ) {
			if ( is_string( $value ) && preg_match( '/(?:name|key|label|header|id)$/iD', (string) $key ) && SecretName::YES === SecretName::grade( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Cleans the key of an array. Most are a plain name.
	 *
	 * @param string $key Key.
	 *
	 * @return string
	 */
	private function key( string $key ): string {
		return preg_match( '/^(?=.{0,64}$)[a-z_-]*+(?:\d{1,6}+[a-z_-]*+){0,2}+$/iD', $key ) ? $key : (string) $this->cleaner->field( $key );
	}
}
