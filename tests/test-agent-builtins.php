<?php
/**
 * The operations that come with agent access, and the rules for registering others.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Builtins;
use TrustedLogin\Agent\ErrorLog;
use TrustedLogin\Agent\Grant;
use TrustedLogin\Agent\Registry;
use TrustedLogin\Agent\Secrets;
use TrustedLogin\Tests\Helpers\AgentProcess;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Runs the operations through the same guard as the route.
 *
 * @group agent
 */
class TrustedLoginAgentBuiltinsTest extends AgentTestCase {

	/**
	 * Main file of the vendor's plugin.
	 *
	 * @var string
	 */
	private $plugin;

	/**
	 * Folder of the vendor's plugin.
	 *
	 * @var string
	 */
	private $plugin_folder;

	/**
	 * Folder with the error logs of a test.
	 *
	 * @var string
	 */
	private $log_folder;

	/**
	 * The time the logs are read at.
	 *
	 * @var int
	 */
	private $now;

	/**
	 * The error_log setting of before the test.
	 *
	 * @var string
	 */
	private $error_log_before;

	public function setUp(): void {
		parent::setUp();

		$this->now              = time();
		$this->error_log_before = (string) ini_get( 'error_log' );
		$this->log_folder       = realpath( sys_get_temp_dir() ) . '/tl-agent-logs-' . wp_generate_password( 12, false );
		$this->plugin           = 'acme-' . strtolower( wp_generate_password( 12, false ) ) . '/acme.php';
		$this->plugin_folder    = WP_PLUGIN_DIR . '/' . dirname( $this->plugin );

		mkdir( $this->log_folder );
		mkdir( $this->plugin_folder );
		file_put_contents( WP_PLUGIN_DIR . '/' . $this->plugin, "<?php\n/**\n * Plugin Name: Acme Support\n * Version: 1.2.3\n * Author: Acme\n */\n" );
		update_option( 'active_plugins', array( $this->plugin ) );
		wp_cache_delete( 'plugins', 'plugins' );
	}

	public function tearDown(): void {
		ini_set( 'error_log', $this->error_log_before );

		foreach ( array( $this->log_folder, $this->plugin_folder ) as $folder ) {
			array_map( 'unlink', glob( $folder . '/*' ) );
			rmdir( $folder );
		}

		parent::tearDown();
	}

	/**
	 * Runs an operation inside the guard.
	 *
	 * @param string $name  Operation.
	 * @param array  $input Input.
	 *
	 * @return array
	 */
	private function run_operation( $name, array $input = array() ) {
		$operation = $this->agent->registry()->get( $name );
		$grant     = new Grant(
			array(
				'id'         => str_repeat( 'a', 32 ),
				'blog_id'    => 1,
				'reference'  => 'x',
				'operations' => '{}',
				'expires_at' => $this->now + 60,
			)
		);

		return $this->agent->run_operation( $operation, $grant, Registry::prepare_input( $operation, $input ) );
	}

	/**
	 * Fails when JSON names a folder of this server.
	 *
	 * @param string $json JSON.
	 */
	private function assert_no_server_path( $json ) {
		$this->assertStringNotContainsString( rtrim( ABSPATH, '/' ), $json, 'The WordPress folder is not in it.' );
		$this->assertDoesNotMatchRegularExpression( '#(?<![\w./\]])/(var|srv|home|usr|tmp|etc|opt|root)/#', $json, 'No absolute path is in it.' );
	}

	public function test_environment_returns_versions_and_no_secret_or_path() {
		$result = $this->run_operation( 'tl-environment' );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( PHP_VERSION, $result['value']->php_version );
		$this->assert_no_server_path( $result['json'] );

		foreach ( array( DB_PASSWORD, DB_USER, DB_NAME, DB_HOST ) as $credential ) {
			if ( strlen( $credential ) > 3 ) {
				$this->assertStringNotContainsString( $credential, $result['json'], 'No database credential is in it.' );
			}
		}

		$this->assertContains( $result['value']->database->type, array( 'mysql', 'mariadb' ) );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', $result['value']->database->version, 'The database version is only its number.' );
		$this->assertIsBool( $result['value']->debug->wp_debug_log, 'A log path in WP_DEBUG_LOG is not returned.' );
	}

	public function test_environment_ignores_the_debug_information_filter() {
		$before = $this->run_operation( 'tl-environment' );

		add_filter(
			'debug_information',
			static function ( $info ) {
				$info['wp-core']['fields']['extra'] = array(
					'label' => 'x',
					'value' => 'LEAK',
				);

				return $info;
			}
		);

		$this->assertSame( $before['json'], $this->run_operation( 'tl-environment' )['json'] );
	}

	public function test_requests_to_other_sites_are_refused_only_while_an_operation_runs() {
		$answer = null;

		add_filter(
			'pre_option_permalink_structure',
			static function ( $value ) use ( &$answer ) {
				$answer = wp_remote_get( 'https://tl-vendor.test/' );

				return $value;
			}
		);

		$result = $this->run_operation( 'tl-environment' );
		remove_all_filters( 'pre_option_permalink_structure' );

		$this->assertTrue( $result['ok'], 'The operation still answers.' );
		$this->assertWPError( $answer );
		$this->assertSame( 'trustedlogin_agent_no_http', $answer->get_error_code() );

		$afterwards = wp_remote_get( 'https://tl-vendor.test/' );

		$this->assertSame( 'tl_test_blocked', $afterwards->get_error_code(), 'The request is only stopped by the test site.' );
	}

	public function test_plugins_returns_only_the_listed_fields() {
		$result = $this->run_operation( 'tl-plugins' );

		$this->assertTrue( $result['ok'] );
		$this->assertNotEmpty( $result['value']->plugins );

		$fields = array_keys( (array) $result['value']->plugins[0] );
		sort( $fields );

		$this->assertSame( array( 'active', 'auto_update', 'file', 'name', 'network_active', 'update_available', 'update_version', 'version' ), $fields );
		$this->assert_no_server_path( $result['json'] );

		$listed = $this->listed_plugin();

		$this->assertSame( 'Acme Support', $listed['name'] );
		$this->assertTrue( $listed['active'] );
	}

	/**
	 * What tl-plugins returns about the vendor's plugin. Other test runs may add plugins meanwhile.
	 *
	 * @return array
	 */
	private function listed_plugin() {
		$plugins = wp_list_filter( $this->run_operation( 'tl-plugins' )['value']->plugins, array( 'file' => $this->plugin ) );

		$this->assertCount( 1, $plugins );

		return (array) reset( $plugins );
	}

	/**
	 * Data that WordPress stores after it looked for updates.
	 *
	 * @param int $time When it looked.
	 *
	 * @return stdClass
	 */
	private function update_data( $time ) {
		return (object) array(
			'last_checked' => $time,
			'response'     => array( $this->plugin => (object) array( 'new_version' => '2.0.0' ) ),
		);
	}

	public function test_plugins_reads_updates_from_the_database() {
		delete_site_option( '_site_transient_update_plugins' );

		$unknown = $this->run_operation( 'tl-plugins' )['value'];

		$this->assertNull( $unknown->updates_checked_at, 'WordPress has not looked for updates.' );
		$this->assertNull( $this->listed_plugin()['update_available'], 'So nobody can say that there is none.' );

		update_site_option( '_site_transient_update_plugins', $this->update_data( 1700000000 ) );

		$this->assertSame( 1700000000, $this->run_operation( 'tl-plugins' )['value']->updates_checked_at );
		$this->assertTrue( $this->listed_plugin()['update_available'] );
		$this->assertSame( '2.0.0', $this->listed_plugin()['update_version'] );
	}

	public function test_plugins_reads_updates_from_an_object_cache() {
		$before = wp_using_ext_object_cache( true );
		update_site_option( '_site_transient_update_plugins', (object) array( 'last_checked' => 1 ) );
		wp_cache_set( 'update_plugins', $this->update_data( 1700000000 ), 'site-transient' );

		try {
			$checked = $this->run_operation( 'tl-plugins' )['value']->updates_checked_at;
			$listed  = $this->listed_plugin();
		} finally {
			wp_cache_delete( 'update_plugins', 'site-transient' );
			wp_using_ext_object_cache( (bool) $before );
		}

		$this->assertSame( 1700000000, $checked );
		$this->assertSame( '2.0.0', $listed['update_version'], 'The database can hold data from before the cache was added.' );
	}

	public function test_plugins_of_other_sites_are_not_listed() {
		$files = wp_list_pluck( $this->run_operation( 'tl-plugins' )['value']->plugins, 'file' );
		$this->assertContains( $this->plugin, $files );

		update_option( 'active_plugins', array() );
		$files = wp_list_pluck( $this->run_operation( 'tl-plugins' )['value']->plugins, 'file' );

		if ( ! is_multisite() ) {
			$this->assertContains( $this->plugin, $files, 'A single site lists its inactive plugins too.' );

			return;
		}

		$this->assertNotContains( $this->plugin, $files, 'Another site of the network can use it.' );

		update_site_option( 'active_sitewide_plugins', array( $this->plugin => time() ) );
		$listed = $this->listed_plugin();
		delete_site_option( 'active_sitewide_plugins' );

		$this->assertTrue( $listed['active'] );
		$this->assertTrue( $listed['network_active'] );
	}

	public function test_plugins_ignores_the_extra_plugin_headers_filter() {
		$before = $this->listed_plugin();

		add_filter(
			'extra_plugin_headers',
			static function ( $headers ) {
				return array_merge( $headers, array( 'Author', 'Another Header' ) );
			}
		);
		wp_cache_delete( 'plugins', 'plugins' );

		$this->assertSame( $before, $this->listed_plugin() );
	}

	public function test_builtin_operations_filter_removes_and_never_adds() {
		add_filter(
			'trustedlogin/acme-support/agent/builtin_operations',
			static function () {
				return array( 'tl-environment', 'not-builtin', 'tl-evil' );
			}
		);
		remove_all_actions( 'trustedlogin/acme-support/agent/register_operations' );

		$registry = new Registry( 'acme-support', new Builtins() );

		$this->assertSame( array( 'tl-environment' ), array_keys( $registry->all() ) );
	}

	/**
	 * An operation that registers without an error.
	 *
	 * @param array $changes Changes to it.
	 *
	 * @return array
	 */
	private function definition( array $changes = array() ) {
		return array_merge(
			array(
				'label'         => 'x',
				'input_schema'  => array(),
				'output_schema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => array( 'a' => array( 'type' => 'string' ) ),
				),
				'permission'    => '__return_true',
				'execute'       => '__return_empty_array',
			),
			$changes
		);
	}

	/**
	 * An output schema with one field.
	 *
	 * @param string $name  Field.
	 * @param array  $field Its schema.
	 *
	 * @return array
	 */
	private function schema_with( $name, array $field ) {
		return array(
			'output_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array( $name => $field ),
			),
		);
	}

	public function test_registration_refuses_unsafe_operations() {
		$this->setExpectedIncorrectUsage( Registry::class . '::register' );

		$registry = new Registry( 'acme-support', new Builtins() );
		$registry->load();

		$open_object = array(
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(),
			),
		);

		$this->assertWPError( $registry->register( 'tl-mine', $this->definition() ), 'Names that start with tl- are reserved.' );
		$this->assertWPError( $registry->register( 'end', $this->definition() ), 'The name end is reserved.' );
		$this->assertWPError( $registry->register( 'Bad_Name', $this->definition() ), 'Capitals and underscores are not allowed.' );
		$this->assertWPError( $registry->register( '404', $this->definition() ), 'PHP and JSON turn digits into a number.' );
		$this->assertWPError( $registry->register( '-status', $this->definition() ), 'A hyphen can not come first.' );
		$this->assertWPError( $registry->register( "status\n", $this->definition() ), 'A new line is not part of a name.' );
		$this->assertTrue( $registry->register( '404-pages', $this->definition() ) );
		$this->assertWPError( $registry->register( 'slow-op', $this->definition( array( 'deadline_seconds' => 16 ) ) ), 'A deadline is at most 15 seconds.' );
		$this->assertWPError( $registry->register( 'leaky', $this->definition( $this->schema_with( 'api_key', array( 'type' => 'string' ) ) ) ), 'A field may not be named like a credential.' );
		$this->assertWPError( $registry->register( 'open', $this->definition( $open_object ) ), 'An object lists its fields.' );
	}

	/**
	 * Fields that can hold more than the schema says, or that are named like a credential.
	 *
	 * @return array[]
	 */
	public function open_fields() {
		$text = array( 'type' => 'string' );

		return array(
			'list without items'       => array( 'rows', array( 'type' => 'array' ) ),
			'list of anything'         => array(
				'rows',
				array(
					'type'  => 'array',
					'items' => array(),
				),
			),
			'list with items of no type' => array(
				'rows',
				array(
					'type'  => 'array',
					'items' => array( 'properties' => array( 'name' => $text ) ),
				),
			),
			'no type'                  => array( 'rows', array() ),
			'unknown type'             => array( 'rows', array( 'type' => 'mixed' ) ),
			'one unknown type'         => array( 'rows', array( 'type' => array( 'string', 'any' ) ) ),
			'no types'                 => array( 'rows', array( 'type' => array() ) ),
			'anyOf'                    => array( 'rows', array( 'anyOf' => array( $text ) ) ),
			'anyOf beside a type'      => array(
				'rows',
				array(
					'type'  => 'string',
					'oneOf' => array( $text ),
				),
			),
			'patternProperties'        => array(
				'rows',
				array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'patternProperties'    => array( '.*' => $text ),
				),
			),
			'apiKey'                   => array( 'apiKey', $text ),
			'license-key'              => array( 'license-key', $text ),
			'privateKey'               => array( 'privateKey', $text ),
			'pwd'                      => array( 'user_pwd', $text ),
		);
	}

	/**
	 * @dataProvider open_fields
	 *
	 * @param string $name  Field.
	 * @param array  $field Its schema.
	 */
	public function test_registration_refuses_an_open_field( $name, array $field ) {
		$this->setExpectedIncorrectUsage( Registry::class . '::register' );

		$registry = new Registry( 'acme-support', new Builtins() );
		$registry->load();

		$this->assertWPError( $registry->register( 'open', $this->definition( $this->schema_with( $name, $field ) ) ) );
	}

	public function test_registration_accepts_a_marked_field_once() {
		$this->setExpectedIncorrectUsage( Registry::class . '::register' );

		$registry = new Registry( 'acme-support', new Builtins() );
		$registry->load();

		$marked = $this->schema_with(
			'token_count',
			array(
				'type'                   => 'integer',
				'x-tl-not-secret'        => true,
				'x-tl-not-secret-reason' => 'A number of tokens used, not a token.',
			)
		);

		$this->assertTrue( $registry->register( 'marked', $this->definition( $marked ) ), 'A field named like a credential needs a reason.' );
		$this->assertWPError( $registry->register( 'marked', $this->definition() ), 'A name registers once.' );
	}

	public function test_hash_does_not_depend_on_the_order_of_keys() {
		$schema    = $this->definition()['output_schema'];
		$reordered = array_reverse( $schema, true );

		$this->assertNotSame( array_keys( $schema ), array_keys( $reordered ) );
		$this->assertSame( Registry::hash( 'a', array(), $schema ), Registry::hash( 'a', array(), $reordered ) );
		$this->assertSame( 64, strlen( Registry::hash( 'a', array(), $schema ) ) );
	}

	/**
	 * A schema with text at every place where a schema can hold a schema.
	 *
	 * @param string $text Text.
	 *
	 * @return array
	 */
	private function schema_with_text( $text ) {
		$field = array(
			'type'                   => 'string',
			'title'                  => $text,
			'description'            => $text,
			'x-tl-not-secret'        => true,
			'x-tl-not-secret-reason' => $text,
		);

		return array(
			'type'                 => 'object',
			'title'                => $text,
			'description'          => $text,
			'additionalProperties' => $field,
			'patternProperties'    => array( 'x' => $field ),
			'properties'           => array(
				'title'       => $field,
				'description' => $field,
				'rows'        => array(
					'type'  => 'array',
					'items' => $field,
				),
				'choice'      => array( 'anyOf' => array( $field ) ),
			),
		);
	}

	public function test_hash_does_not_depend_on_text_for_people() {
		$english = $this->schema_with_text( 'Site title' );
		$german  = $this->schema_with_text( 'Titel der Website' );
		$hash    = Registry::hash( 'a', $english, $english );

		$this->assertSame( $hash, Registry::hash( 'a', $german, $german ), 'A translation or a new wording changes nothing that the customer allowed.' );

		// A field can be named `title`. What it holds is part of what the customer allowed.
		$german['properties']['title']['type'] = 'integer';
		$this->assertNotSame( $hash, Registry::hash( 'a', $german, $english ) );

		unset( $german['properties']['title'] );
		$this->assertNotSame( $hash, Registry::hash( 'a', $german, $english ) );
	}

	public function test_input_has_the_types_of_the_schema() {
		$operation = array(
			'input_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'drafts' => array( 'type' => 'boolean' ),
					'ids'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'integer' ),
					),
					'number' => array(
						'type'    => 'integer',
						'default' => '7',
					),
				),
			),
		);

		$input = array(
			'drafts' => 'false',
			'ids'    => '1,2',
		);

		$this->assertSame(
			array(
				'drafts' => false,
				'ids'    => array( 1, 2 ),
				'number' => 7,
			),
			Registry::prepare_input( $operation, $input )
		);
		$this->assertWPError( Registry::prepare_input( $operation, array( 'drafts' => 'no idea' ) ) );
	}

	public function test_output_with_a_secret_of_the_site_is_withheld_in_every_form() {
		$name = is_multisite() ? 'update_site_option' : 'update_option';
		$salt = 'q3/Wm&v<K9"p2 z!';
		$name( 'secure_auth_salt', $salt );

		$operation = array(
			'output_schema'    => $this->definition()['output_schema'],
			'max_output_bytes' => 1000,
		);

		foreach ( array( $salt, wp_json_encode( array( 'x' => $salt ) ), esc_html( $salt ), rawurlencode( $salt ), 'https://example.com/?x=' . urlencode( $salt ), var_export( $salt, true ) ) as $text ) {
			$output = Registry::prepare_output( $operation, array( 'a' => "before {$text} after" ) );

			$this->assertWPError( $output, $text );
			$this->assertSame( 'withheld_secret', $output->get_error_code() );
		}

		$this->assertIsArray( Registry::prepare_output( $operation, array( 'a' => 'q3/Wm' ) ) );
	}

	public function test_output_with_a_secret_of_digits_is_withheld_also_as_a_number() {
		$name = is_multisite() ? 'update_site_option' : 'update_option';
		$name( 'secure_auth_salt', '73162548' );

		$operation = array(
			'output_schema'    => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array( 'n' => array( 'type' => 'number' ) ),
			),
			'max_output_bytes' => 1000,
		);

		foreach ( array( 73162548, 73162548.0, 173162548 ) as $number ) {
			$this->assertWPError( Registry::prepare_output( $operation, array( 'n' => $number ) ) );
		}

		$this->assertIsArray( Registry::prepare_output( $operation, array( 'n' => 7316254 ) ) );
	}

	public function test_output_must_match_the_schema_and_the_size_limit() {
		$operation = array(
			'output_schema'    => $this->definition()['output_schema'],
			'max_output_bytes' => 100,
		);

		$undeclared = array(
			'a' => 'kept',
			'b' => 'not declared',
		);
		$too_large  = Registry::prepare_output( $operation, array( 'a' => str_repeat( 'x', 200 ) ) );

		$this->assertWPError( Registry::prepare_output( $operation, $undeclared ) );

		$operation['output_schema']['properties']['n'] = array( 'type' => 'number' );
		$no_json                                       = Registry::prepare_output( $operation, array( 'n' => INF ) );

		$this->assertWPError( $no_json, 'JSON has no such number.' );
		$this->assertSame( 'invalid_output', $no_json->get_error_code() );
		$this->assertWPError( $too_large );
		$this->assertSame( 'output_too_large', $too_large->get_error_code() );
	}

	/**
	 * @dataProvider texts_by_size
	 *
	 * @param string $part     Characters the result is made of.
	 * @param int    $size     Their size as the site sends them.
	 */
	public function test_every_result_that_is_sent_fits_in_what_the_vendor_takes( $part, $size ) {
		$text  = '';
		$added = $this->agent->registry()->register(
			'large',
			$this->definition(
				array(
					'max_output_bytes' => 5000000,
					'execute'          => static function () use ( &$text ) {
						return array( 'a' => $text );
					},
				)
			)
		);
		$this->assertTrue( $added );

		$grant = $this->mint( array( 'large' ) );

		// The JSON around the text takes a few bytes too.
		$text   = str_repeat( $part, (int) ( 999980 / $size ) );
		$answer = $this->call( $grant, 'large' );

		$this->assertSame( 200, $answer[0] );
		$this->assertLessThan( 1048576, strlen( $answer[2] ), 'The Connector takes less than 1 MB.' );

		$text = str_repeat( $part, (int) ( 1048540 / $size ) );

		$this->assert_refused( 503, 'withheld', $this->call( $grant, 'large' ) );
		$this->assertContains( 'outcome(withheld:output_too_large)', $this->event_names( $grant['id'] ) );
	}

	public function texts_by_size() {
		return array(
			'letters that are sent as they are' => array( 'x', 1 ),
			'letters that are sent escaped'     => array( 'é', 6 ),
			'slashes'                           => array( '/', 2 ),
		);
	}

	public function test_reading_errors_creates_no_salts() {
		global $wpdb;

		$salts = static function () use ( $wpdb ) {
			return $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name REGEXP '^(auth|secure_auth|logged_in|nonce)_(key|salt)$' ORDER BY option_name" );
		};

		$before = $salts();
		Secrets::for_log();

		if ( ! is_multisite() ) {
			$this->assertTrue( $this->run_operation( 'tl-php-errors' )['ok'] );
		}

		$this->assertSame( $before, $salts() );
	}

	public function test_agent_code_never_calls_wp_salt() {
		$code = '';

		foreach ( glob( dirname( __DIR__ ) . '/src/Agent/*.php' ) as $file ) {
			foreach ( token_get_all( file_get_contents( $file ) ) as $token ) {
				$is_comment = is_array( $token ) && in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true );

				if ( ! $is_comment ) {
					$code .= is_array( $token ) ? $token[1] : $token;
				}
			}
		}

		$this->assertStringContainsString( 'class ErrorLog', $code );
		$this->assertStringNotContainsString( 'wp_salt(', $code );
	}

	/**
	 * Reads the log at `debug.log` in the test's folder, as on a site with WP_DEBUG_LOG on.
	 *
	 * @param array $input   Input of the operation.
	 * @param array $changes Changes to the site's settings.
	 *
	 * @return array
	 */
	private function read_log( array $input = array(), array $changes = array() ) {
		$log = new ErrorLog(
			array_merge(
				array(
					'wp_debug_log'   => true,
					'ini_cfg'        => false,
					'ini_runtime'    => $this->log_folder . '/debug.log',
					'secrets'        => array(),
					'names'          => array(),
					'abspath'        => ABSPATH,
					'content_dir'    => $this->log_folder,
					'forbidden_dirs' => array( WP_PLUGIN_DIR, get_theme_root() ),
					'wp_config'      => ABSPATH . 'wp-config.php',
				),
				$changes
			)
		);

		return $log->read( $input, $this->now );
	}

	/**
	 * The start of a log line.
	 *
	 * @param int $age Seconds ago.
	 *
	 * @return string
	 */
	private function stamp( $age = 30 ) {
		return '[' . gmdate( 'd-M-Y H:i:s', $this->now - $age ) . ' UTC] ';
	}

	/**
	 * Writes a log in the test's folder.
	 *
	 * @param string[] $lines Lines.
	 * @param string   $name  File name.
	 *
	 * @return string Its path.
	 */
	private function write_log( array $lines, $name = 'debug.log' ) {
		file_put_contents( $this->log_folder . '/' . $name, implode( "\n", $lines ) . "\n" );

		return $this->log_folder . '/' . $name;
	}

	public function test_reads_the_debug_log_but_not_through_a_link() {
		$log = $this->write_log( array( $this->stamp() . 'PHP Warning:  Something in ' . ABSPATH . 'wp-includes/load.php on line 3' ), 'real.log' );

		symlink( $log, $this->log_folder . '/debug.log' );
		$linked = $this->read_log();

		$this->assertFalse( $linked['available'] );
		$this->assertSame( 'log_unavailable', $linked['reason'] );

		unlink( $this->log_folder . '/debug.log' );
		copy( $log, $this->log_folder . '/debug.log' );
		$read = $this->read_log();

		$this->assertTrue( $read['available'] );
		$this->assertCount( 1, $read['entries'] );
		$this->assertSame( 'wp_debug_log', $read['source'] );
	}

	public function test_refuses_a_log_outside_the_expected_places() {
		$line      = $this->stamp() . 'PHP Warning:  Something';
		$elsewhere = $this->write_log( array( $line ), 'elsewhere.log' );
		$in_plugin = $this->plugin_folder . '/test.log';

		$this->write_log( array( $line ) );
		file_put_contents( $in_plugin, $line . "\n" );

		$this->assertTrue( $this->read_log()['available'], 'The log can be read.' );
		$this->assertFalse( $this->read_log( array(), array( 'ini_runtime' => $elsewhere ) )['available'], 'PHP writes to another file.' );

		foreach ( array( ABSPATH . 'wp-config.php', $in_plugin ) as $path ) {
			$changes = array(
				'wp_debug_log' => $path,
				'ini_runtime'  => $path,
			);

			$this->assertFalse( $this->read_log( array(), $changes )['available'], $path );
		}

	}

	public function test_php_errors_is_offered_only_on_a_single_site() {
		if ( is_multisite() ) {
			$this->assertNull( $this->agent->registry()->get( 'tl-php-errors' ), 'The log of a network can hold errors of its other sites.' );

			return;
		}

		ini_set( 'error_log', $this->write_log( array( $this->stamp() . 'PHP Warning:  Something' ), 'elsewhere.log' ) );
		$result = $this->run_operation( 'tl-php-errors' );

		$this->assertTrue( $result['ok'] );
		$this->assertFalse( $result['value']->available, 'PHP writes to a file the site did not set.' );
	}

	public function test_reads_only_the_end_of_a_large_log() {
		$line  = $this->stamp() . 'PHP Notice:  Filler line ' . str_repeat( 'z', 100 ) . "\n";
		$chunk = str_repeat( $line, 10000 );
		$file  = fopen( $this->log_folder . '/debug.log', 'wb' );

		while ( ftell( $file ) < 50 * 1024 * 1024 ) {
			fwrite( $file, $chunk );
		}
		fclose( $file );

		$memory  = memory_get_usage();
		$started = microtime( true );

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			memory_reset_peak_usage();
		}

		$read    = $this->read_log();
		$seconds = microtime( true ) - $started;

		if ( function_exists( 'memory_reset_peak_usage' ) ) {
			$this->assertLessThan( 25 * 1024 * 1024, memory_get_peak_usage() - $memory, 'The log is not read as a whole.' );
		}

		$this->assertTrue( $read['available'] );
		$this->assertLessThanOrEqual( (int) ceil( 512 * 1024 / strlen( $line ) ) + 1, $read['lines_scanned'] );
		$this->assertLessThan( 5, $seconds );
	}

	public function test_removes_the_secrets_of_the_site_itself() {
		$name = is_multisite() ? 'update_site_option' : 'update_option';
		$salt = 'Stored/salt "1" <' . wp_generate_password( 20, false );
		$name( 'nonce_salt', $salt );

		$process = new AgentProcess( 'errors' );
		$start   = $this->stamp() . 'PHP Warning:  ';
		$end     = ' in {ABSPATH}wp-includes/load.php on line 1';
		$process->give(
			array(
				$start . "one {AUTH_KEY} two {$salt} three " . wp_json_encode( $salt ) . ' four' . $end,
				$start . 'license {ACME_LICENSE_KEY} end' . $end,
				$start . 'database ({DB_NAME}) of ({DB_USER}) on ({DB_HOST}) with ({DB_PASSWORD}) end' . $end,
				$start . 'include({ABSPATH}wp-content/plugins/woocommerce/a.php): Failed' . $end,
			)
		);
		$read = $process->answer();
		$text = implode( "\n", wp_list_pluck( $read['entries'], 'message' ) );

		$this->assertCount( 4, $read['entries'] );
		$this->assertStringContainsString( 'one [secret] two [secret] three "[secret]" four', $text );
		$this->assertStringContainsString( 'license [secret] end', $text );
		$this->assertStringContainsString( 'include(./wp-content/plugins/woocommerce/a.php): Failed in ./wp-includes/load.php', $text, 'A constant that holds the name of a plugin does not hide its files.' );

		foreach ( array( '{DB_NAME}', '{DB_USER}', '{DB_HOST}', '{DB_PASSWORD}' ) as $constant ) {
			$value = $read['constants'][ $constant ];

			if ( strlen( $value ) >= 4 ) {
				$this->assertStringNotContainsString( "({$value})", $text );
			}
		}
	}

	public function test_removes_what_a_real_database_error_repeats() {
		global $wpdb;

		$log = $this->write_log( array() );
		ini_set( 'error_log', $log );
		$suppressed = $wpdb->suppress_errors( false );
		$shown      = $wpdb->hide_errors();

		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value) VALUES ('O'Brien, 14 Harbour Road', '091 555 0142')" );
		$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value) SELECT CONCAT('mary.byrne_14_Harbour', n), '' FROM (SELECT 1 AS n UNION ALL SELECT 1) AS twice" );
		$wpdb->query( "SELECT *\nFROM {$wpdb->options}\nWHERE option_name = 'O'Brien\nHarbour Road'" );

		$wpdb->suppress_errors( $suppressed );
		$wpdb->show_errors( $shown );
		ini_set( 'error_log', $this->error_log_before );

		$this->assertStringContainsString( 'Harbour', file_get_contents( $log ), 'WordPress logged the errors.' );

		$this->now = time() + 1;
		$read      = $this->read_log();
		$text      = implode( "\n", wp_list_pluck( $read['entries'], 'message' ) );

		$this->assertCount( 3, $read['entries'] );
		$this->assertStringContainsString( 'Duplicate entry [value] for key', $text );
		$this->assertSame( 3, substr_count( $text, ' made by ' ), 'Each error names the functions that ran the query.' );
		$this->assertStringContainsString( __FUNCTION__, $text );

		foreach ( array( 'Brien', 'byrne', 'Harbour', '0142', 'INSERT', 'SELECT' ) as $private ) {
			$this->assertStringNotContainsString( $private, $text );
		}
	}

	public function test_removes_secrets_and_personal_data() {
		$password = 'Pw-' . wp_generate_password( 20, false );
		$salt     = 'salt-' . wp_generate_password( 40, false );
		$start    = $this->stamp() . 'PHP Warning:  ';

		$this->write_log(
			array(
				$start . "db pass {$password} and salt {$salt} here",
				$start . 'stripe sk_live_' . '51HabcdefGHIJKLmnop aws AKIA' . 'ABCDEFGHIJKLMNOP done',
				$start . 'jwt eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTY3ODkwIn0.dozjgNryP4J3jVmNHl0w5N_XgL0n3I9PlFUP0THsR8U end',
				$start . 'header Authorization: Bearer abc.def-ghi_jkl123 end',
				$start . 'mail jane.doe@example.org card 4111111111111111 ip 203.0.113.9 v6 2001:db8::1 end',
				$start . 'url https://user:pw@shop.example.com/cart?session=abc#frag end',
				$start . str_repeat( 'p', 985 ) . " {$password} tail",
				$this->stamp() . "WordPress database error Table 'x.wp_users' doesn't exist for query SELECT * FROM wp_users WHERE user_email = 'leak@example.org' made by require('wp-blog-header.php'), wp, WP->main",
				$this->stamp() . 'PHP Fatal error:  Uncaught Error: boom in ' . ABSPATH . 'wp-content/plugins/x/y.php:12',
				'Stack trace:',
				'#0 ' . ABSPATH . "wp-includes/class-wp-hook.php(324): do_thing('customer-secret-arg', Object(WP_User))",
				'#1 /srv/other/lib/a/b/c.php(9): other(Array)',
				$start . 'api_key=abcdef12345 and "password": "hunter2" and token: zzz end',
				$this->stamp() . 'PHP Notice:  hex 0123456789abcdef0123456789abcdef01 and b64 QWxhZGRpbjpvcGVuIHNlc2FtZQQWxhZGRpbjpvcGVuIHNlc2Ft end',
			)
		);

		$read = $this->read_log( array( 'max_entries' => 100 ), array( 'secrets' => array( $password, $salt ) ) );
		$json = (string) wp_json_encode( $read, JSON_UNESCAPED_SLASHES );

		$removed = array( $password, $salt, 'sk_live_51', 'AKIA' . 'ABCDEFGHIJKLMNOP', 'eyJhbGciOiJIUzI1NiJ9', 'abc.def-ghi_jkl123', 'jane.doe', '4111111111111111', '203.0.113.9', '2001:db8::1', 'user:pw', 'session=abc', 'frag', 'SELECT', 'leak@example.org', 'customer-secret-arg', 'Object(WP_User)', 'hunter2', 'abcdef12345', '0123456789abcdef0123456789abcdef01', 'QWxhZGRpbjpvcGVuIHNlc2FtZQ' );

		foreach ( $removed as $text ) {
			$this->assertStringNotContainsString( $text, $json );
		}

		$this->assertStringNotContainsString( substr( $password, 0, 8 ), $json, 'A secret cut by the line limit is removed.' );
		$this->assertStringContainsString( 'made by require', $json, 'A database error keeps the functions that called it.' );
		$this->assertStringContainsString( 'do_thing(...)', $json, 'The arguments of a stack frame are left out.' );
		$this->assertStringContainsString( './wp-content/plugins/x/y.php', $json, 'A path in WordPress is relative.' );
		$this->assertStringContainsString( '[path]/b/c.php', $json, 'Another path keeps two parts.' );
		$this->assertStringContainsString( 'https://shop.example.com/cart', $json, 'An address keeps its host and path.' );
		$this->assert_no_server_path( $json );

		foreach ( $read['entries'] as $entry ) {
			foreach ( explode( "\n", $entry['message'] ) as $line ) {
				$this->assertLessThanOrEqual( 1000, mb_strlen( $line ) );
			}
		}

		$found = $this->read_log( array( 'contains' => 'boom' ) );

		$this->assertCount( 1, $found['entries'], 'The contains filter finds the entry.' );
		$this->assertSame( 'fatal', $found['entries'][0]['level'] );
	}

	public function test_leaves_out_old_lines_and_counts_repeated_ones() {
		$this->write_log(
			array(
				$this->stamp( 2 * HOUR_IN_SECONDS ) . 'PHP Warning:  old',
				$this->stamp() . 'PHP Warning:  new',
				$this->stamp() . 'PHP Warning:  new',
				'random line',
			)
		);

		$read = $this->read_log( array( 'since_minutes' => 60 ) );

		$this->assertCount( 1, $read['entries'] );
		$this->assertSame( 2, $read['entries'][0]['count'] );
	}

	public function test_a_shared_server_log_gives_only_this_sites_lines() {
		$log = $this->write_log(
			array(
				$this->stamp() . 'PHP Warning:  ours in ' . ABSPATH . 'wp-includes/load.php on line 1',
				$this->stamp() . 'PHP Warning:  theirs in /srv/othersite/wp-includes/load.php on line 1',
				$this->stamp() . 'PHP Warning:  no path at all',
			),
			'shared.log'
		);

		$read = $this->read_log(
			array(),
			array(
				'wp_debug_log' => null,
				'ini_cfg'      => $log,
				'ini_runtime'  => $log,
			)
		);

		$this->assertSame( 'php_ini', $read['source'] );
		$this->assertCount( 1, $read['entries'] );
		$this->assertStringContainsString( 'ours', $read['entries'][0]['message'] );
	}

	public function test_reads_a_log_with_broken_text() {
		$broken = $this->stamp() . "PHP Warning:  bad \xC3\x28 bytes \x00\x07 here";

		$this->write_log( array( $broken, str_repeat( 'q', 2 * 1024 * 1024 ) ) );
		$with_long_line = $this->read_log();
		$json           = wp_json_encode( $with_long_line, JSON_UNESCAPED_SLASHES );

		$this->assertTrue( $with_long_line['available'] );
		$this->assertIsString( $json );
		$this->assertLessThan( 65536, strlen( $json ) );

		$this->write_log( array( $broken ) );
		$read = $this->read_log();

		$this->assertCount( 1, $read['entries'] );
		$this->assertStringNotContainsString( "\x00", $read['entries'][0]['message'] );
		$this->assertIsString( wp_json_encode( $read ) );
	}

	public function test_a_long_result_is_cut_and_says_so() {
		$lines = array();

		for ( $i = 0; $i < 100; $i++ ) {
			$lines[] = $this->stamp() . "PHP Warning:  entry {$i} " . str_repeat( 'w ', 450 );
		}

		$this->write_log( $lines );
		$read = $this->read_log( array( 'max_entries' => 100 ) );

		$this->assertLessThanOrEqual( 65536, strlen( wp_json_encode( $read, JSON_UNESCAPED_SLASHES ) ) );
		$this->assertTrue( $read['truncated'] );
	}
}
