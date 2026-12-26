<?php
/**
 * The test helper a vendor runs its own agent actions with.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\OperationCheck;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * @group agent
 */
class TrustedLoginAgentOperationCheckTest extends AgentTestCase {

	/**
	 * Folder the operations write to.
	 *
	 * @var string
	 */
	private $folder;

	public function setUp(): void {
		parent::setUp();

		$this->folder = get_temp_dir() . 'tl-operation-check-' . wp_generate_password( 12, false );
		mkdir( $this->folder );
		file_put_contents( $this->folder . '/kept.txt', 'before' );
	}

	public function tearDown(): void {
		global $wpdb;

		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}made_by_an_action" );
		array_map( 'unlink', glob( $this->folder . '/*' ) );
		rmdir( $this->folder );

		parent::tearDown();
	}

	/**
	 * Registers an operation and checks it.
	 *
	 * @param callable $execute What it does.
	 * @param array    $args    Changes to its definition.
	 * @param array    $input   Input.
	 *
	 * @return array Report.
	 */
	private function check( callable $execute, array $args = array(), array $input = array() ) {
		$added = $this->agent->registry()->register(
			'checked',
			array_merge(
				array(
					'label'         => 'Checked',
					'output_schema' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'properties'           => array( 'text' => array( 'type' => 'string' ) ),
					),
					'permission'    => '__return_true',
					'execute'       => $execute,
				),
				$args
			)
		);

		$this->assertTrue( $added );

		return $this->checker()->run( 'checked', $input );
	}

	private function checker(): OperationCheck {
		return new OperationCheck( $this->client->agent(), array( $this->folder ) );
	}

	public function test_a_good_action_gives_the_result_an_agent_gets_and_no_changes() {
		$seen   = array();
		$report = $this->check(
			static function ( $grant, $input ) use ( &$seen ) {
				$seen = array( get_current_user_id(), $grant->allows( 'checked' ), $input );

				return array( 'text' => get_option( 'blogname' ) );
			}
		);

		$this->assertSame(
			array(
				'error'   => '',
				'detail'  => '',
				'result'  => array( 'text' => get_option( 'blogname' ) ),
				'refused' => array(),
				'changes' => array(),
			),
			$report
		);
		$this->assertSame( array( 0, true, array() ), $seen, 'It runs without a logged-in user, as an agent\'s call does.' );
		$this->assertSame( 1, get_current_user_id() );
	}

	/**
	 * @dataProvider changes_the_guard_does_not_stop
	 */
	public function test_a_change_that_the_guard_does_not_stop_is_reported( callable $change, $expected ) {
		global $wpdb;

		$folder = $this->folder;
		$report = $this->check(
			static function () use ( $change, $folder ) {
				call_user_func( $change, $folder );

				return array( 'text' => 'done' );
			}
		);

		$expected = strtr(
			$expected,
			array(
				'{prefix}' => $wpdb->prefix,
				'{folder}' => $folder,
			)
		);

		$this->assertSame( array( '', array( $expected ) ), array( $report['error'], $report['changes'] ) );
	}

	public function changes_the_guard_does_not_stop() {
		return array(
			'a row, through the connection of WordPress' => array(
				static function () {
					// WordPress's test library starts a transaction like this one before each test.
					$GLOBALS['wpdb']->dbh->query( 'START TRANSACTION' );
					$GLOBALS['wpdb']->dbh->query( "INSERT INTO {$GLOBALS['wpdb']->options} (option_name, option_value) VALUES ('made_by_an_action', '1')" );
				},
				'option made_by_an_action',
			),
			'a row, through a connection of its own'     => array(
				static function () {
					// Reads in this transaction keep their old answers.
					$GLOBALS['wpdb']->dbh->query( 'START TRANSACTION' );
					$GLOBALS['wpdb']->dbh->query( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->usermeta}" )->free();

					$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
					$other->dbh->query( "INSERT INTO {$GLOBALS['wpdb']->usermeta} (user_id, meta_key, meta_value) VALUES (1, 'made_by_an_action', '1')" );
				},
				'table {prefix}usermeta',
			),
			'a table'                                    => array(
				static function () {
					$GLOBALS['wpdb']->dbh->query( "CREATE TABLE {$GLOBALS['wpdb']->prefix}made_by_an_action (id int)" );
				},
				'table {prefix}made_by_an_action',
			),
			'a new file'                                 => array(
				static function ( $folder ) {
					file_put_contents( $folder . '/new.txt', '' );
				},
				'file {folder}/new.txt',
			),
			'a file with the same length'                => array(
				static function ( $folder ) {
					file_put_contents( $folder . '/kept.txt', 'after!' );
				},
				'file {folder}/kept.txt',
			),
			'a deleted file'                             => array(
				static function ( $folder ) {
					unlink( $folder . '/kept.txt' );
				},
				'file {folder}/kept.txt',
			),
		);
	}

	public function test_what_the_guard_stops_is_reported() {
		$report = $this->check(
			static function () {
				wp_remote_get( 'https://tl-vendor.test/' );
				wp_mail( 'nobody@example.com', 'x', 'y' );

				return array( 'text' => 'done' );
			}
		);

		$this->assertSame( array( '', array( 'http', 'mail' ) ), array( $report['error'], $report['refused'] ) );

		$report = $this->checker()->run( 'sdk-test-write' );

		$this->assertSame( array( 'guard:sql', null, array( 'sql' ), array() ), array( $report['error'], $report['result'], $report['refused'], $report['changes'] ) );
	}

	/**
	 * @dataProvider mistakes
	 */
	public function test_a_mistake_is_explained( $error, $detail, callable $execute, array $args = array(), array $input = array() ) {
		$report = $this->check( $execute, $args, $input );

		$this->assertSame( array( $error, null ), array( $report['error'], $report['result'] ) );
		$this->assertStringContainsString( $detail, $report['detail'] );
	}

	public function mistakes() {
		$answer = static function () {
			return array( 'text' => 'done' );
		};

		return array(
			'a field of another type'   => array(
				'invalid_output',
				'output[text] is not of type string.',
				static function () {
					return array( 'text' => 5 );
				},
			),
			'an exception'              => array(
				'exception',
				'No such entry in ' . __FILE__,
				static function () {
					throw new Exception( 'No such entry' );
				},
			),
			'an error it returns'       => array(
				'vendor:no_entry',
				'No such entry',
				static function () {
					return new WP_Error( 'no_entry', 'No such entry' );
				},
			),
			'an input it does not take' => array(
				'invalid_input',
				'input[id]',
				$answer,
				array(
					'input_schema' => array(
						'type'       => 'object',
						'properties' => array( 'id' => array( 'type' => 'integer' ) ),
					),
				),
				array( 'id' => 'x' ),
			),
			'a permission it refuses'   => array(
				'permission:no',
				'Not this entry',
				$answer,
				array(
					'permission' => static function () {
						return new WP_Error( 'no', 'Not this entry' );
					},
				),
			),
			'too slow'                  => array(
				'deadline',
				'1 seconds',
				static function () {
					sleep( 1 );

					return array( 'text' => 'done' );
				},
				array( 'deadline_seconds' => 1 ),
			),
		);
	}

	public function test_an_action_that_was_not_registered_says_why() {
		$this->setExpectedIncorrectUsage( 'TrustedLogin\Agent\Registry::register' );
		$this->agent->registry()->register( 'no-label', array() );

		$report = $this->checker()->run( 'no-label' );

		$this->assertSame( array( 'unknown_operation', 'Operations need a label.' ), array( $report['error'], $report['detail'] ) );
		$this->assertSame( 'unknown_operation', $this->checker()->run( 'no-such-action' )['error'] );
	}

	/**
	 * @dataProvider definitions_with_a_mistake
	 */
	public function test_an_action_with_a_mistake_in_its_definition_is_not_registered( array $changes, $code, $message ) {
		$this->setExpectedIncorrectUsage( 'TrustedLogin\Agent\Registry::register' );

		$works = array(
			'label'         => 'Works',
			'output_schema' => array(
				'type'                 => 'object',
				'additionalProperties' => false,
			),
			'permission'    => '__return_true',
			'execute'       => '__return_empty_array',
		);

		$this->assertTrue( $this->agent->registry()->register( 'works', $works ) );

		$refused = $this->agent->registry()->register( 'mistake', array_merge( $works, $changes ) );

		$this->assertWPError( $refused );
		$this->assertSame( array( $code, $message ), array( $refused->get_error_code(), $refused->get_error_message() ) );
		$this->assertNull( $this->agent->registry()->get( 'mistake' ) );
	}

	public function definitions_with_a_mistake() {
		$output = static function ( array $properties ) {
			return array(
				'output_schema' => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => $properties,
				),
			);
		};

		return array(
			'no permission check'      => array( array( 'permission' => null ), 'missing_callable', 'Operations need permission and execute callables.' ),
			'a function that is gone'  => array( array( 'execute' => 'acme_no_such_function' ), 'missing_callable', 'Operations need permission and execute callables.' ),
			'input that is a list'     => array( array( 'input_schema' => array( 'type' => 'array' ) ), 'invalid_input_schema', 'The input schema must describe an object.' ),
			'input that is text'       => array( array( 'input_schema' => 'id' ), 'invalid_input_schema', 'The input schema must describe an object.' ),
			'output that is a list'    => array( array( 'output_schema' => array( 'type' => 'array' ) ), 'invalid_output_schema', 'The output schema must describe an object.' ),
			'no description of output' => array( array( 'output_schema' => null ), 'invalid_output_schema', 'The output schema must describe an object.' ),
			'a field that is text'     => array( $output( array( 'title' => 'string' ) ), 'invalid_output_schema', 'output.title is not a schema.' ),
		);
	}

	public function test_the_action_in_the_guide_works() {
		$guide = file_get_contents( dirname( __DIR__ ) . '/docs/agent-access.md' );

		$this->assertSame( 1, preg_match( "/## Write an action.*?```php\n(add_action\([^\n]*register_operations.*?)```/s", $guide, $match ) );
		eval( str_replace( 'trustedlogin/pro-block-builder/', 'trustedlogin/' . AgentSite::NS . '/', $match[1] ) );

		$this->client = AgentSite::start();

		$post = wp_insert_post(
			array(
				'post_type'    => 'pbb_template',
				'post_status'  => 'publish',
				'post_title'   => 'Header',
				'post_content' => 'CUSTOMER TEXT',
			)
		);

		$found   = $this->checker()->run( 'get-template', array( 'id' => (string) $post ) );
		$missing = $this->checker()->run( 'get-template', array( 'id' => 1 ) );

		wp_delete_post( $post, true );

		$this->assertSame( array( '', array(), array() ), array( $found['error'], $found['refused'], $found['changes'] ), $found['detail'] );
		$this->assertSame( array( true, 'Header', 'publish' ), array( $found['result']['found'], $found['result']['title'], $found['result']['status'] ) );
		$this->assertSame( array( 'found' => false ), $missing['result'] );
	}

	public function test_the_actions_of_the_sdk_change_nothing() {
		$check  = new OperationCheck( $this->client->agent() );
		$names  = is_multisite() ? array( 'tl-environment', 'tl-plugins' ) : array( 'tl-environment', 'tl-plugins', 'tl-site-health', 'tl-php-errors' );
		$listed = array_values( preg_grep( '/^tl-/', array_keys( $this->agent->registry()->all() ) ) );

		$this->assertSame( $names, $listed );

		foreach ( $names as $name ) {
			$report = $check->run( $name );

			// WordPress asks whether it can reach wordpress.org while it builds the report.
			$refused = 'tl-site-health' === $name ? array( 'http' ) : array();

			$this->assertSame( array( '', $refused, array() ), array( $report['error'], $report['refused'], $report['changes'] ), $name );
			$this->assertNotEmpty( $report['result'], $name );
		}
	}
}
