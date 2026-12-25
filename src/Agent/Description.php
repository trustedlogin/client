<?php
/**
 * What a vendor's plugin has for agents to read.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

use TrustedLogin\Config;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes operations from the vendor's setting `agent/can_read`. Each entry is
 * one kind of object, settings, or the custom code that changes the plugin.
 */
final class Description {

	/**
	 * What each kind can have. The first list says which kind it is.
	 */
	const KINDS = array(
		'objects'     => array( array( 'post_type', 'list' ), array( 'fields', 'read' ) ),
		'settings'    => array( array( 'options' ), array( 'read' ) ),
		'custom code' => array( array( 'prefix', 'hooks', 'words', 'templates' ), array( 'skip_plugins', 'code' ) ),
	);

	/**
	 * What every kind can have.
	 */
	const TEXTS = array( 'label', 'description', 'warning', 'sensitive', 'plugin' );

	/**
	 * The vendor's settings of agent access.
	 */
	const SETTINGS = array( 'enabled', 'actors', 'ai_provider', 'can_read' );

	/**
	 * Config.
	 *
	 * @var Config
	 */
	private $config;

	/**
	 * Constructor.
	 *
	 * @param Config $config Config.
	 */
	public function __construct( Config $config ) {
		$this->config = $config;
	}

	/**
	 * Adds what this plugin has. Two plugins of a vendor can share a namespace,
	 * and only one copy of the SDK acts for it, so each adds its own here.
	 *
	 * @param mixed $all What others added.
	 *
	 * @return array
	 */
	public function add( $all ): array {
		$all     = is_array( $all ) ? $all : array();
		$own     = $this->config->get_setting( 'agent/can_read' );
		$own     = is_callable( $own ) ? call_user_func( $own ) : $own;
		$unknown = array_diff( array_keys( (array) $this->config->get_setting( 'agent' ) ), self::SETTINGS );

		if ( $unknown ) {
			self::complain( sprintf( 'There is no setting agent/%s. The settings are: %s.', implode( ', agent/', $unknown ), implode( ', ', self::SETTINGS ) ) );
		}

		if ( null !== $own && ! is_array( $own ) ) {
			self::complain( 'agent/can_read is a list, or a function that returns one.' );
			$own = array();
		}

		foreach ( (array) $own as $name => $args ) {
			$args  = is_array( $args ) ? $args + array( 'plugin' => (string) $this->config->get_setting( 'vendor/title', '' ) ) : $args;
			$other = $all[ $name ] ?? $args;

			if ( $other !== $args ) {
				self::complain( sprintf( 'Another plugin already describes `%s`. Give one of them another name.', $name ) );
			}

			$all[ $name ] = $other;
		}

		return $all;
	}

	/**
	 * Tells the vendor's developer what is wrong.
	 *
	 * @param string $message Message.
	 *
	 * @return void
	 */
	private static function complain( string $message ): void {
		if ( function_exists( '_doing_it_wrong' ) ) {
			_doing_it_wrong( 'agent/can_read', esc_html( $message ), '1.13.0' );
		}
	}

	/**
	 * The operations of one entry.
	 *
	 * @param string $name Name of the entry.
	 * @param mixed  $args What it has.
	 *
	 * @throws \InvalidArgumentException When it is wrong.
	 *
	 * @return array<string, array> Definitions by name.
	 */
	public static function definitions( string $name, $args ): array {
		$args  = is_array( $args ) ? $args : array();
		$kinds = array_filter(
			self::KINDS,
			static function ( $names ) use ( $args ) {
				return (bool) array_intersect_key( $args, array_flip( $names[0] ) );
			}
		);

		if ( 1 !== count( $kinds ) ) {
			throw new \InvalidArgumentException( $kinds ? esc_html( sprintf( 'It mixes %s. Make an entry for each.', implode( ' and ', array_keys( $kinds ) ) ) ) : 'It needs post_type, list, options or prefix, to say what to read.' );
		}

		$kind    = (string) key( $kinds );
		$known   = array_merge( $kinds[ $kind ][0], $kinds[ $kind ][1], self::TEXTS );
		$unknown = array_diff( array_keys( $args ), $known );

		if ( $unknown ) {
			// A misspelled name would be left out without a word.
			throw new \InvalidArgumentException( esc_html( sprintf( 'It has no use for `%s`. For %s it can have: %s.', implode( '`, `', $unknown ), $kind, implode( ', ', $known ) ) ) );
		}

		if ( '' === (string) ( $args['plugin'] ?? '' ) ) {
			$args['plugin'] = __( 'this plugin', 'trustedlogin' );
		}

		if ( 'custom code' === $kind ) {
			return ( new CustomCode( $args ) )->definitions( $name, $args );
		}

		return array( $name => 'objects' === $kind ? Objects::definition( $name, $args ) : Objects::settings_definition( $args ) );
	}

	/**
	 * Fills the parts of a definition that the vendor can leave out.
	 *
	 * @param array $args       What the vendor gave.
	 * @param array $definition Definition.
	 *
	 * @return array
	 */
	public static function with_texts( array $args, array $definition ): array {
		foreach ( array( 'label', 'description', 'warning' ) as $text ) {
			$given               = (string) ( $args[ $text ] ?? '' );
			$definition[ $text ] = '' === $given ? (string) ( $definition[ $text ] ?? self::warning() ) : $given;
		}

		$definition['has_own_warning'] = ! empty( $args['warning'] );

		return $definition + array(
			'permission'       => '__return_true',
			'deadline_seconds' => 15,
		);
	}

	/**
	 * The warning that all of them share.
	 *
	 * @return string
	 */
	public static function warning(): string {
		return __( 'What the agent reads here can include personal data, or say something about your business. The agent\'s AI provider will read it.', 'trustedlogin' ) . ' ' . self::about_cleaning();
	}

	/**
	 * What is removed from a result before it leaves the site, and what is not.
	 *
	 * @return string
	 */
	public static function about_cleaning(): string {
		return __( 'Email and IP addresses, card numbers, and keys that are named as one or look random are removed. Names, phone numbers, addresses and passwords you chose yourself can stay.', 'trustedlogin' );
	}
}
