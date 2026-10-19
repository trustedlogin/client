<?php
/**
 * Registrar handed to vendors.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Passed to `trustedlogin/{ns}/agent/register_operations`.
 */
final class Registrar {

	/**
	 * Registry.
	 *
	 * @var Registry
	 */
	private $registry;

	/**
	 * Constructor.
	 *
	 * @param Registry $registry Registry.
	 */
	public function __construct( Registry $registry ) {
		$this->registry = $registry;
	}

	/**
	 * Registers a read operation for agents.
	 *
	 * @param string $name Name: 1 to 64 of a-z, 0-9, -. `end` and `tl-*` are reserved.
	 * @param array  $args {
	 *     Operation definition.
	 *
	 *     @type string   $label            Shown on the grant screen.
	 *     @type string   $description      Shown on the grant screen.
	 *     @type array    $input_schema     JSON schema of the input object.
	 *     @type array    $output_schema    JSON schema of the output object; additionalProperties false at every level.
	 *     @type callable $permission       ( Grant $grant, array $input ): true|WP_Error.
	 *     @type callable $execute          ( Grant $grant, array $input ): array|WP_Error.
	 *     @type int      $deadline_seconds At most 15. Default 10.
	 *     @type int      $max_output_bytes Default 65536.
	 *     @type bool     $sensitive        Listed unchecked on the grant screen. Default false.
	 *     @type string   $warning          Shown beside a sensitive operation.
	 * }
	 *
	 * @return true|\WP_Error
	 */
	public function add( string $name, array $args ) {
		return $this->registry->register( $name, $args, false );
	}
}
