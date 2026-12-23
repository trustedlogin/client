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
	 * Lets agents look at one kind of object of your plugin, such as its forms.
	 *
	 * Adds one operation. It lists the objects, and reads one with the fields
	 * you list. Nothing else leaves the site. Values are cleaned of keys,
	 * server folders and personal data as well as it can.
	 *
	 * @since 1.13.0
	 *
	 * @param string $name Name of the operation, such as `forms`.
	 * @param array  $args {
	 *     What to read.
	 *
	 *     @type string   $label       Shown on the grant screen, such as "Look at your Acme forms".
	 *     @type string   $post_type   Post type of the objects.
	 *     @type array    $fields      Meta keys, and `post_content`, `post_excerpt`, `post_name`, `post_parent` or
	 *                                 `menu_order`. To read only some keys of an array or of JSON, use
	 *                                 `'_acme_form' => array( 'layout', 'rules' )`.
	 *     @type callable $list        In place of `post_type`: ( string $search, int $limit, int $offset ): array of arrays
	 *                                 with `id`, `title`, `status`, `created` and `modified`.
	 *     @type callable $read        In place of `post_type`: ( string $id ): array|null, with the values of `fields` by name.
	 *     @type string   $description Shown on the grant screen. Default: the names of the fields.
	 *     @type string   $warning     Shown beside it when it is sensitive.
	 *     @type bool     $sensitive   Listed unchecked on the grant screen. Default true.
	 * }
	 *
	 * @return true|\WP_Error
	 */
	public function add_objects( string $name, array $args ) {
		return $this->describe(
			$name,
			static function () use ( $name, $args ) {
				return Objects::definition( $name, $args );
			}
		);
	}

	/**
	 * Lets agents read settings of your plugin.
	 *
	 * Adds one operation. It reads the options you list. Of an option that is
	 * read in part, the agent also gets the names of the other keys, without
	 * their values.
	 *
	 * @since 1.13.0
	 *
	 * @param string $name Name of the operation, such as `settings`.
	 * @param array  $args {
	 *     What to read.
	 *
	 *     @type string   $label       Shown on the grant screen, such as "Look at Acme settings".
	 *     @type array    $fields      Names of options: `array( 'acme_currency', 'acme_options' => array( 'cache', 'columns' ) )`.
	 *     @type callable $read        When the settings are not options: (): array, with the values of `fields` by name.
	 *     @type string   $description Shown on the grant screen. Default: the names of the settings.
	 *     @type string   $warning     Shown beside it when it is sensitive.
	 *     @type bool     $sensitive   Listed unchecked on the grant screen. Default true.
	 * }
	 *
	 * @return true|\WP_Error
	 */
	public function add_settings( string $name, array $args ) {
		return $this->describe(
			$name,
			static function () use ( $args ) {
				return Objects::settings_definition( $args );
			}
		);
	}

	/**
	 * Lets agents see the custom code that changes your plugin.
	 *
	 * Adds `$name`, which lists functions of others on your hooks, templates
	 * that the theme replaces, and active snippets that name one of your hooks
	 * or words. On a single site it also adds `{$name}-source`, which reads the
	 * code of what is in that list: from the theme, must-use plugins and
	 * snippets, but not from other plugins.
	 *
	 * @since 1.13.0
	 *
	 * @param string $name Name of the operation, such as `custom-code`. At most 57 characters.
	 * @param array  $args {
	 *     What to look for.
	 *
	 *     @type string[] $hooks        How the names of your hooks start: `array( 'acme_', 'acme/' )`.
	 *     @type string[] $words        Other words in snippets that show they change your plugin, such as `.acme-` in CSS.
	 *     @type string[] $templates    Folders in a theme that replace your templates: `array( 'acme' )`.
	 *     @type string[] $skip_plugins Folders of other plugins of yours, whose functions are left out: `array( 'acme-*' )`.
	 *     @type string   $label        Shown on the grant screen, such as "List custom code that changes Acme".
	 *     @type string   $description  Shown on the grant screen.
	 *     @type string   $warning      Shown beside it when it is sensitive.
	 *     @type bool     $sensitive    Listed unchecked on the grant screen. Default true.
	 *     @type array    $read         `label`, `description` and `warning` of the operation that reads the code. It is always
	 *                                  sensitive. Use false to leave it out.
	 * }
	 *
	 * @return true|\WP_Error
	 */
	public function add_custom_code( string $name, array $args ) {
		$added = $this->describe(
			$name,
			static function () use ( $args ) {
				return ( new CustomCode( $args ) )->list_definition( $args );
			}
		);

		if ( true !== $added || false === ( $args['read'] ?? null ) || ! CustomCode::can_read() ) {
			return $added;
		}

		return $this->describe(
			$name . '-source',
			static function () use ( $args ) {
				return ( new CustomCode( $args ) )->read_definition( $args );
			}
		);
	}

	/**
	 * Registers an operation that the SDK makes from what the vendor described.
	 *
	 * @param string   $name Name.
	 * @param callable $make Makes its definition.
	 *
	 * @return true|\WP_Error
	 */
	private function describe( string $name, callable $make ) {
		try {
			return $this->registry->register( $name, call_user_func( $make ) );
		} catch ( \InvalidArgumentException $e ) {
			return $this->registry->refuse( $name, new \WP_Error( 'invalid_description', $e->getMessage() ) );
		}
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
	 * @param string $name Name: 1 to 64 of a-z, 0-9, -, with at least one letter and no hyphen first. `end` and `tl-*` are reserved.
	 * @param array  $args {
	 *     Operation definition.
	 *
	 *     @type string   $label            Shown on the grant screen.
	 *     @type string   $description      Shown on the grant screen.
	 *     @type array    $input_schema     JSON schema of the input object. The input has the types it gives.
	 *     @type array    $output_schema    JSON schema of the output object, see above.
	 *     @type callable $permission       ( $grant, array $input ): true|WP_Error.
	 *     @type callable $execute          ( $grant, array $input ): array|WP_Error.
	 *     @type int      $deadline_seconds At most 15. Default 10.
	 *     @type int      $max_output_bytes Of the result as JSON. At most 1000000. Default 65536.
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
