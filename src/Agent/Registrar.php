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
	 * While `permission` and `execute` run, only SQL that reads is sent to the
	 * database. The agent gets no result when either of them:
	 *
	 * - writes to the database. Transients are the exception: WordPress can
	 *   delete one that is over when you read it. That write, and your own
	 *   writes to transients, are skipped and the operation goes on.
	 * - switches to another site of a network.
	 * - ends an output buffer it did not start, or ends the request with
	 *   exit(), wp_die() or wp_send_json().
	 *
	 * Mail is not sent, HTTP requests return a WP_Error, and everything they
	 * print is thrown away.
	 *
	 * The output schema has to name everything that can leave the site: give
	 * every field a `type`, every array `items`, and set additionalProperties
	 * to false in every object. `anyOf`, `oneOf`, `allOf` and
	 * `patternProperties` are refused. Title, description and
	 * `x-tl-not-secret-reason` in a schema can be translated.
	 *
	 * Do not give `$grant` a class of the SDK as its type: another copy of the
	 * SDK, with another PHP prefix, can run the operation.
	 *
	 * @since 1.13.0
	 *
	 * @param string $name Name: 1 to 64 of a-z, 0-9, -, with at least one letter and no hyphen first. `end`, `check` and `tl-*` are reserved.
	 * @param array  $args {
	 *     Operation definition. An argument that is not on this list is refused.
	 *
	 *     @type string   $label            Shown on the grant screen.
	 *     @type string   $description      Shown on the grant screen.
	 *     @type array    $input_schema     JSON schema of the input object. The input has the types it gives.
	 *     @type array    $output_schema    JSON schema of the output object, see above.
	 *     @type callable $permission       ( $grant, array $input ): true|WP_Error.
	 *     @type callable $execute          ( $grant, array $input ): array|WP_Error.
	 *     @type int      $deadline_seconds At most 15. Default 10.
	 *     @type int      $max_output_bytes Of the result as JSON. At most 1000000. Default 65536.
	 *     @type bool     $sensitive        Changes nothing: every operation of a vendor is sensitive and starts unticked.
	 *     @type string   $warning          Shown below the label.
	 * }
	 *
	 * @return true|\WP_Error
	 */
	public function add( string $name, array $args ) {
		return $this->registry->register( $name, $args, false );
	}
}
