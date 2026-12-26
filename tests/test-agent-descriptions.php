<?php
/**
 * The actions the SDK makes from what a vendor describes: its objects, its
 * settings, and custom code that changes the plugin.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\CustomCode;
use TrustedLogin\Agent\Description;
use TrustedLogin\Agent\Fields;
use TrustedLogin\Agent\OperationCheck;
use TrustedLogin\Agent\Registry;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * @group agent
 */
class TrustedLoginAgentDescriptionsTest extends AgentTestCase {

	/**
	 * Posts to delete after a test.
	 *
	 * @var int[]
	 */
	private $posts = array();

	/**
	 * Folders to remove after a test.
	 *
	 * @var string[]
	 */
	private $folders = array();

	/**
	 * Theme folder of a test, with its files.
	 *
	 * @var string
	 */
	private $theme = '';

	public function setUp(): void {
		parent::setUp();

		register_post_type( 'acme_form', array( 'label' => 'Forms' ) );
	}

	public function tearDown(): void {
		global $wpdb;

		unregister_post_type( 'acme_form' );

		foreach ( $this->posts as $post ) {
			wp_delete_post( $post, true );
		}

		array_map( array( $this, 'remove_folder' ), $this->folders );

		$this->folders = array();
		$this->posts   = array();

		foreach ( array( 'snippets', 'gf_addon_feed', 'gf_form' ) as $table ) {
			$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$table}" );
		}

		unregister_taxonomy( 'wpcode_type' );
		unregister_taxonomy( 'wpcode_location' );

		foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
			if ( 0 === strpos( $hook, 'acme_' ) ) {
				remove_all_filters( $hook );
			}
		}

		parent::tearDown();
	}

	/**
	 * Makes a folder that is removed after the test.
	 *
	 * @param string $folder Folder.
	 *
	 * @return string
	 */
	private function make_folder( $folder ) {
		$this->assertTrue( mkdir( $folder ), $folder );
		$this->folders[] = $folder;

		return $folder;
	}

	private function remove_folder( $folder ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $folder, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $file ) {
			$file->isDir() && ! $file->isLink() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
		}

		rmdir( $folder );
	}

	/**
	 * Adds an entry of the vendor's setting `agent/can_read`.
	 *
	 * @param string $name Name.
	 * @param mixed  $args What it has.
	 *
	 * @return true|WP_Error
	 */
	private function describe( $name, $args ) {
		return $this->agent->registry()->describe( $name, $args );
	}

	/**
	 * Runs an action the way an agent's call does and checks that it changes nothing.
	 *
	 * @param string $name  Action.
	 * @param array  $input Input.
	 *
	 * @return array Result.
	 */
	private function run_action( $name, array $input = array() ) {
		$report = ( new OperationCheck( $this->client->agent(), array( $this->theme ? $this->theme : __DIR__ . '/Helpers' ) ) )->run( $name, $input );

		$this->assertSame( array( '', array(), array() ), array( $report['error'], $report['refused'], $report['changes'] ), $report['detail'] );

		return $report['result'];
	}

	private function add_post( array $post, array $meta = array() ) {
		$id = wp_insert_post(
			wp_slash(
				array_merge(
					array(
						'post_type'   => 'acme_form',
						'post_status' => 'publish',
						'post_title'  => 'A form',
					),
					$post
				)
			)
		);

		foreach ( $meta as $key => $value ) {
			add_post_meta( $id, $key, wp_slash( $value ) );
		}

		$this->posts[] = $id;

		return $id;
	}

	/**
	 * Values of an object or of the settings, by name.
	 *
	 * @param array $result Result.
	 *
	 * @return array
	 */
	private function values( array $result ) {
		$values = array();

		foreach ( $result['fields'] as $field ) {
			$values[ $field['name'] ] = array_key_exists( 'json', $field ) ? json_decode( $field['json'], true ) : $field['value'];
		}

		return $values;
	}

	private function add_forms( array $changes = array() ) {
		return $this->describe(
			'forms',
			array_merge(
				array(
					'label'     => 'Look at your forms',
					'post_type' => 'acme_form',
					'fields'    => array( 'post_name', '_acme_layout', '_acme_form' => array( 'rules', 'mail' => array( 'subject' ) ) ),
				),
				$changes
			)
		);
	}

	public function test_an_object_has_only_the_fields_on_the_list() {
		$this->assertTrue( $this->add_forms() );

		$id = $this->add_post(
			array(
				'post_title'   => 'Contact <b>jane@customer.example</b>',
				'post_name'    => 'contact',
				'post_content' => 'NOT-LISTED-CONTENT',
			),
			array(
				'_acme_layout' => array(
					'columns' => 2,
					'api_key' => 'NOT-SHOWN-KEY',
					'to'      => 'jane@customer.example',
					'mail'    => '{"smtp_pass":"NOT-SHOWN-PASS","port":25}',
					'tokens'  => array( 'live' => 'NOT-SHOWN-TOKEN' ),
					'card'    => 4111111111111111,
					'headers' => array(
						array(
							'custom_key'   => 'X-Api-Key',
							'custom_value' => 'NOT-SHOWN-HEADER',
						),
						array(
							'custom_key'   => 'Accept',
							'custom_value' => 'text/html',
						),
					),
					'x7Kp9LmQ2vRt5WzNa' => 1,
					'y7Kp9LmQ2vRt5WzNa' => 2,
					'by'      => array( 'bob@customer.example' => 1 ),
					'rules'   => array(
						array(
							'key'   => '3',
							'value' => 'Approved',
						),
					),
				),
				'_acme_form'   => '{"rules":["a","b"],"mail":{"subject":"Hello","to":"NOT-LISTED-ADDRESS"},"stripe":"NOT-LISTED-KEY"}',
				'_acme_other'  => 'NOT-LISTED-META',
			)
		);

		$result = $this->run_action( 'forms', array( 'id' => (string) $id ) );
		$object = $result['objects'][0];

		$this->assertSame( array( 'acme_form', 1, false ), array( $result['type'], count( $result['objects'] ), $result['more'] ) );
		$this->assertSame( array( (string) $id, 'Contact [email]', 'publish' ), array( $object['id'], $object['title'], $object['status'] ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $object['modified'] );
		$this->assertSame(
			array(
				'post_name'               => 'contact',
				'_acme_layout'            => array(
					'columns' => 2,
					'api_key' => '[redacted]',
					'to'      => '[email]',
					'mail'    => array(
						'smtp_pass' => '[redacted]',
						'port'      => 25,
					),
					'tokens'  => '[redacted]',
					'card'    => '[number]',
					'headers' => array(
						array(
							'custom_key'   => 'X-Api-Key',
							'custom_value' => '[redacted]',
						),
						array(
							'custom_key'   => 'Accept',
							'custom_value' => 'text/html',
						),
					),
					'[redacted]'   => 1,
					'[redacted] 2' => 2,
					'by'      => array( '[email]' => 1 ),
					'rules'   => array(
						array(
							'key'   => '3',
							'value' => 'Approved',
						),
					),
				),
				'_acme_form.rules'        => array( 'a', 'b' ),
				'_acme_form.mail.subject' => 'Hello',
			),
			$this->values( $object )
		);
		$this->assertSame( array( '_acme_form.mail.to', '_acme_form.stripe' ), $object['not_shown'] );
		$this->assertDoesNotMatchRegularExpression( '/NOT-LISTED|NOT-SHOWN|customer\.example/', wp_json_encode( $result ) );
	}

	public function test_a_field_that_is_not_set_is_null() {
		$this->add_forms();

		$id = $this->add_post( array(), array( '_acme_form' => 'no list' ) );

		$this->assertSame(
			array(
				'post_name'               => 'a-form',
				'_acme_layout'            => null,
				'_acme_form.rules'        => null,
				'_acme_form.mail.subject' => null,
			),
			$this->values( $this->run_action( 'forms', array( 'id' => (string) $id ) )['objects'][0] )
		);
	}

	public function test_a_meta_key_with_several_values_gives_all_of_them() {
		$this->add_forms();

		$id = $this->add_post( array(), array( '_acme_layout' => 'first' ) );
		add_post_meta( $id, '_acme_layout', 'second' );

		$this->assertSame( array( 'first', 'second' ), $this->values( $this->run_action( 'forms', array( 'id' => (string) $id ) )['objects'][0] )['_acme_layout'] );
	}

	public function test_the_list_has_the_last_changed_first_and_no_fields() {
		global $wpdb;

		$this->add_forms();

		$ids = array(
			$this->add_post( array( 'post_title' => 'Old 100%' ) ),
			$this->add_post(
				array(
					'post_title'  => 'New',
					'post_status' => 'draft',
				)
			),
			$this->add_post( array( 'post_status' => 'auto-draft' ) ),
			$this->add_post( array( 'post_type' => 'acme_other' ) ),
		);

		update_option( 'timezone_string', 'America/New_York' );
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2020-01-01 22:04:05',
				'post_modified_gmt' => '2020-01-02 03:04:05',
			),
			array( 'ID' => $ids[0] )
		);
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_modified'     => '2020-07-01 22:04:05',
				'post_modified_gmt' => '0000-00-00 00:00:00',
			),
			array( 'ID' => $ids[1] )
		);

		$objects = $this->run_action( 'forms' )['objects'];

		$this->assertSame( array( 'New', 'Old 100%' ), array_column( $objects, 'title' ) );
		$this->assertSame( array( 'id', 'title', 'status', 'created', 'modified' ), array_values( array_intersect( array( 'id', 'title', 'status', 'created', 'modified', 'fields', 'not_shown' ), array_keys( $objects[0] ) ) ) );
		$this->assertSame( array( 'draft', '2020-07-02T02:04:05Z' ), array( $objects[0]['status'], $objects[0]['modified'] ), 'WordPress stores no UTC date for a draft.' );
		$this->assertSame( '2020-01-02T03:04:05Z', $objects[1]['modified'] );
		$this->assertSame( array( 'Old 100%' ), array_column( $this->run_action( 'forms', array( 'search' => '0%' ) )['objects'], 'title' ) );
		$this->assertSame( array(), $this->run_action( 'forms', array( 'search' => '_' ) )['objects'], 'It is text, not a pattern.' );

		foreach ( range( 1, 51 ) as $number ) {
			$this->add_post( array( 'post_title' => "Top 10 list {$number}" ) );
		}

		$this->assertSame( array( 'Old 100%' ), array_column( $this->run_action( 'forms', array( 'search' => '0%' ) )['objects'], 'title' ), 'Others do not take its place on the page.' );

		$this->add_post( array( 'post_title' => 'Orders of jane@customer.example' ) );
		$this->assertSame( array( 'Orders of [email]' ), array_column( $this->run_action( 'forms', array( 'search' => 'orders' ) )['objects'], 'title' ) );
		$this->assertSame( array(), $this->run_action( 'forms', array( 'search' => 'jane@' ) )['objects'], 'A search does not tell what was taken out of a title.' );
		$this->assertSame( array(), $this->run_action( 'forms', array( 'id' => (string) $ids[2] ) )['objects'], 'Not a post that was never saved.' );
		$this->assertSame( array(), $this->run_action( 'forms', array( 'id' => (string) $ids[3] ) )['objects'], 'Not a post of another type.' );
		$this->assertSame( array(), $this->run_action( 'forms', array( 'id' => $ids[0] . 'x' ) )['objects'] );
	}

	public function test_objects_from_functions_come_in_pages() {
		$asked = array();

		$this->assertTrue(
			$this->describe(
				'feeds',
				array(
					'label'  => 'Look at your feeds',
					'fields' => array( 'rule' ),
					'list'   => static function ( $search, $limit, $offset ) use ( &$asked ) {
						$asked[] = array( $search, $limit, $offset );
						$items   = array();

						for ( $i = $offset; $i < min( 60, $offset + $limit ); $i++ ) {
							$items[] = array(
								'id'     => $i,
								'title'  => "Feed {$i}",
								'secret' => 'NOT-LISTED',
							);
						}

						return $items;
					},
					'read'   => static function ( $id ) {
						return '7' === $id ? array(
							'title' => 'Seven',
							'rule'  => 'all',
							'other' => 'NOT-LISTED',
						) : null;
					},
				)
			)
		);

		$first  = $this->run_action( 'feeds' );
		$second = $this->run_action(
			'feeds',
			array(
				'page'   => 2,
				'search' => 'eed',
			)
		);
		$one    = $this->run_action( 'feeds', array( 'id' => '7' ) );

		$this->assertSame( array( array( '', 51, 0 ), array( 'eed', 51, 50 ) ), $asked );
		$this->assertSame( array( 'feeds', 50, true ), array( $first['type'], count( $first['objects'] ), $first['more'] ) );
		$this->assertSame( array( 10, false ), array( count( $second['objects'] ), $second['more'] ) );
		$this->assertSame( array( '7', 'Seven', array( 'rule' => 'all' ) ), array( $one['objects'][0]['id'], $one['objects'][0]['title'], $this->values( $one['objects'][0] ) ) );
		$this->assertSame( array(), $this->run_action( 'feeds', array( 'id' => '8' ) )['objects'] );
		$this->assertStringNotContainsString( 'NOT-LISTED', wp_json_encode( array( $first, $one ) ) );
	}

	public function test_settings_are_read_from_options_or_a_function() {
		update_option(
			'acme_options',
			array(
				'cache'          => true,
				'columns'        => 3,
				'webhook'        => 'https://hooks.example.com/catch/12/NOT-SHOWN',
				'credentials'    => array(
					'live'   => 'NOT-SHOWN-LIVE',
					'status' => 'connected',
				),
				'license_status' => 'valid',
				'license_key'    => 'NOT-SHOWN-LICENSE',
				'license_data'   => array(
					'label' => 'Plan 2',
					'code'  => 'NOT-SHOWN-2',
				),
				'from'           => 'NOT-LISTED',
			)
		);
		update_option( 'acme_note', "Call 203.0.113.77\nor x7Kp9LmQ2vRt5WzNa and https://hooks.example.com/catch/12/NOT-SHOWN" );

		$this->assertTrue(
			$this->describe(
				'settings',
				array(
					'label'  => 'Look at settings',
					'options' => array( 'acme_note', 'acme_missing', 'acme_options' => array( 'cache', 'columns', 'webhook', 'credentials' => array( 'live', 'status' ), 'license_status', 'license_key', 'license_data' ) ),
				)
			)
		);

		$result = $this->run_action( 'settings' );

		$this->assertSame(
			array(
				'acme_note'                   => 'Call [ip] or [redacted] and https://hooks.example.com/[redacted]',
				'acme_missing'                => null,
				'acme_options.cache'          => true,
				'acme_options.columns'        => 3,
				'acme_options.webhook'        => '[redacted]',
				'acme_options.credentials.live' => '[redacted]',
				'acme_options.credentials.status' => 'connected',
				'acme_options.license_status' => 'valid',
				'acme_options.license_key'    => '[redacted]',
				'acme_options.license_data'   => array(
					'label' => 'Plan 2',
					'code'  => '[redacted]',
				),
			),
			$this->values( $result )
		);
		$this->assertSame( array( array( 'acme_options.from' ), false ), array( $result['not_shown'], $result['truncated'] ) );

		$this->describe(
			'own-settings',
			array(
				'label'  => 'Look at settings',
				'options' => array( 'currency' ),
				'read'    => static function () {
					return array(
						'currency' => 'EUR',
						'other'    => 'NOT-LISTED',
					);
				},
			)
		);

		$this->assertSame( array( 'currency' => 'EUR' ), $this->values( $this->run_action( 'own-settings' ) ) );
	}

	/**
	 * The name of an option can have dots in it.
	 */
	public function test_an_option_whose_whole_name_is_one_of_a_credential_is_redacted() {
		update_option( 'acme.api_key.value', 'plain words' );
		$this->describe( 'dots', array( 'options' => array( 'acme.api_key.value' ) ) );

		$this->assertSame( array( 'acme.api_key.value' => '[redacted]' ), $this->values( $this->run_action( 'dots' ) ) );
	}

	public function test_a_number_that_json_does_not_have_is_null() {
		update_option( 'acme_ratio', INF );
		update_option( 'acme_sizes', array( 'a' => NAN, 'b' => 1.5 ) );
		$this->describe( 'settings', array( 'options' => array( 'acme_ratio', 'acme_sizes' => array( 'a', 'b' ) ) ) );

		$this->assertSame(
			array(
				'acme_ratio'   => null,
				'acme_sizes.a' => null,
				'acme_sizes.b' => 1.5,
			),
			$this->values( $this->run_action( 'settings' ) )
		);
	}

	public function test_too_much_is_left_out_and_said() {
		update_option( 'acme_large', array_fill( 0, 60, str_repeat( 'word ', 750 ) ) );
		update_option( 'acme_small', 'small' );
		update_option( 'acme_many', array_fill_keys( array_map( 'strval', range( 1000, 1000 + Fields::MAX_NOT_SHOWN ) ), 1 ) );
		update_option( 'acme_deep', json_decode( str_repeat( '[', 20 ) . '"deep"' . str_repeat( ']', 20 ), true ) );

		$add = function ( $name, array $fields ) {
			$this->describe(
				$name,
				array(
					'label'   => 'Settings',
					'options' => $fields,
				)
			);

			return $this->run_action( $name );
		};

		$large = $add( 'large', array( 'acme_large', 'acme_small' ) );
		$many  = $add( 'many', array( 'acme_many' => array( 'x' ) ) );
		$deep  = $add( 'deep', array( 'acme_deep' ) );

		$this->assertSame( array( array( 'acme_small' => 'small' ), true ), array( $this->values( $large ), $large['truncated'] ) );
		$this->assertSame( array( Fields::MAX_NOT_SHOWN, true ), array( count( $many['not_shown'] ), $many['truncated'] ) );
		$this->assertStringNotContainsString( 'deep"', $deep['fields'][0]['json'] );
	}

	public function test_stops_reading_when_the_time_is_up() {
		$read = ( new Fields( array( 'a', 'b' ) ) )->read( '__return_empty_string', false, 0 );

		$this->assertSame( array( array(), true ), array( $read['fields'], $read['truncated'] ) );
	}

	public function test_a_longer_list_needs_a_new_permission() {
		$hash = function ( callable $add ) {
			$copy = clone $this->agent->registry();

			$this->assertTrue( $add( $copy ) );

			return $copy->get( 'same' )['hash'];
		};

		$entry    = static function ( array $args ) {
			return static function ( Registry $registry ) use ( $args ) {
				return $registry->describe( 'same', $args );
			};
		};
		$settings = static function ( array $options ) use ( $entry ) {
			return $entry( array( 'options' => $options ) );
		};
		$objects  = static function ( $type ) use ( $entry ) {
			return $entry(
				array(
					'post_type' => $type,
					'fields'    => array( 'a' ),
				)
			);
		};

		$this->assertSame( $hash( $settings( array( 'a' ) ) ), $hash( $settings( array( 'a' ) ) ) );
		$this->assertNotSame( $hash( $settings( array( 'a' ) ) ), $hash( $settings( array( 'a', 'b' ) ) ) );
		$this->assertNotSame( $hash( $settings( array( 'a' => array( 'x' ) ) ) ), $hash( $settings( array( 'a' => array( 'x', 'y' ) ) ) ) );
		$this->assertNotSame( $hash( $settings( array( 'a.x' ) ) ), $hash( $settings( array( 'a' => array( 'x' ) ) ) ), 'An option with a dot in its name is another one.' );
		$this->assertSame( $hash( $settings( array( 'a.x' ) ) ), $hash( $settings( array( 'a.x' => 'Text for the customer' ) ) ), 'A text is no change.' );
		$this->assertNotSame( $hash( $objects( 'acme_form' ) ), $hash( $objects( 'page' ) ) );

		$searches = array(
			array( 'prefix' => 'acme' ),
			array( 'prefix' => array( 'acme', 'gform' ) ),
			// The same word finds something else as a hook, as a word and as a folder.
			array(
				'prefix' => 'acme',
				'hooks'  => array( 'gk/acme' ),
			),
			array(
				'prefix' => 'acme',
				'words'  => array( 'gk/acme' ),
			),
			array(
				'prefix'    => 'acme',
				'templates' => array( 'gk/acme' ),
			),
			array(
				'prefix'       => 'acme',
				'skip_plugins' => array( 'acme-*' ),
			),
		);

		$this->assertCount( count( $searches ), array_unique( array_map( $hash, array_map( $entry, $searches ) ) ) );
	}

	public function test_every_action_starts_unticked_whatever_the_vendor_says() {
		$this->add_forms();
		$this->add_forms_as( 'open-forms', array( 'sensitive' => false ) );
		$this->describe(
			'custom-code',
			array(
				'prefix'    => 'acme',
				'sensitive' => false,
				'code'      => array( 'label' => 'Read it' ),
			)
		);

		$all = $this->agent->registry()->all();

		$this->assertTrue( $all['forms']['sensitive'] );
		$this->assertStringContainsString( 'post_name, _acme_layout, _acme_form.rules, _acme_form.mail.subject', $all['forms']['description'] );
		$this->assertNotSame( '', $all['forms']['warning'] );
		$this->assertTrue( $all['open-forms']['sensitive'] );
		$this->assertTrue( $all['custom-code']['sensitive'] );
		$this->assertTrue( $all['get-settings']['sensitive'], 'One that the vendor wrote.' );
		$this->assertFalse( $all['tl-environment']['sensitive'] );
		$this->assertSame( ! is_multisite(), isset( $all['custom-code-source'] ), 'Code is not read on a network.' );

		if ( ! is_multisite() ) {
			$this->assertSame( array( 'Read it', true ), array( $all['custom-code-source']['label'], $all['custom-code-source']['sensitive'] ), 'Reading code is always sensitive.' );
		}
	}

	public function test_a_vendor_can_leave_out_reading_the_code() {
		foreach ( array( 'with' => true, 'without' => false ) as $name => $code ) {
			$added = $this->describe( $name, array( 'prefix' => 'acme', 'code' => $code ) );

			$this->assertTrue( $added );
			$this->assertNotNull( $this->agent->registry()->get( $name ) );
			$this->assertSame( $code && ! is_multisite(), null !== $this->agent->registry()->get( $name . '-source' ) );
		}
	}

	private function add_forms_as( $name, array $changes ) {
		$this->describe(
			$name,
			$changes + array(
				'label'     => 'Forms',
				'post_type' => 'acme_form',
				'fields'    => array_map( 'strval', range( 100, 138 ) ),
			)
		);

		$this->assertStringContainsString( '129 and 9 more', $this->agent->registry()->get( $name )['description'] );
	}

	public function test_the_description_in_the_guide_works() {
		$guide = file_get_contents( dirname( __DIR__ ) . '/docs/agent-access.md' );

		$this->assertSame( 1, preg_match( "/## Describe your plugin.*?```php\n'agent' => (array\(.*?),\n```/s", $guide, $match ) );

		register_post_type( 'pbb_template', array( 'label' => 'Block Templates' ) );
		update_option( 'pbb_settings', array( 'columns' => 3 ) );
		$this->start_with( eval( "return {$match[1]};" ), 'Pro Block Builder' );

		$names = array( 'templates', 'settings', 'custom-code', 'custom-code-source' );
		$names = is_multisite() ? array_slice( $names, 0, 3 ) : $names;
		$all   = $this->agent->registry()->all();

		$this->assertSame( $names, array_values( array_intersect( $names, array_keys( $all ) ) ) );
		$this->assertSame( array(), $this->agent->registry()->errors() );
		$this->assertSame( array(), $this->run_action( 'templates' )['objects'] );
		$this->assertSame( 3, $this->values( $this->run_action( 'settings' ) )['pbb_settings.columns'] );
		$this->assertContains( 'hook: pbb_', $this->run_action( 'custom-code' )['looked_for'] );

		// What the guide says the customer reads.
		foreach ( array( 'templates', 'settings' ) as $name ) {
			$this->assertStringContainsString( "☐ {$all[ $name ]['label']} (Details: \"{$all[ $name ]['description']}\")\n", $guide );
		}

		foreach ( array_slice( $names, 2 ) as $name ) {
			$this->assertStringContainsString( "☐ {$all[ $name ]['label']}\n", $guide );
		}

		unregister_post_type( 'pbb_template' );
	}

	/**
	 * Starts the vendor's plugin again.
	 *
	 * @param array  $settings Its `agent` settings.
	 * @param string $title    Its title.
	 */
	private function start_with( array $settings, $title = 'Acme' ) {
		$vendor = array_merge( AgentSite::settings()['vendor'], array( 'title' => $title ) );

		$this->client = AgentSite::start( $settings, array( 'vendor' => $vendor ) );
		$this->agent  = AgentSite::agent();
	}

	public function test_the_customer_reads_the_texts_of_the_vendor() {
		update_option( 'acme_options', array( 'columns' => 3 ) );
		$this->start_with(
			array(
				'can_read' => array(
					'forms'    => array(
						'post_type' => 'acme_form',
						'fields'    => array(
							'post_name',
							'_acme_form' => array( 'rules' => 'Rules' ),
						),
					),
					'settings' => array(
						'options' => array(
							'acme_options' => array( 'columns' => 'Columns' ),
						),
					),
					'plain'    => array(
						'options' => array( 'acme_note' => 'Note' ),
						'plugin'  => 'Acme Pro',
					),
					'own'      => array(
						'options'     => array( 'acme_note' => 'Note' ),
						'label'       => 'My label',
						'description' => 'My description',
						'warning'     => 'My warning',
					),
				),
			)
		);

		$all = $this->agent->registry()->all();

		$this->assertSame( array( 'Read Forms', 'A list with titles, status and dates. Of each one also: post_name, Rules. Of others that are stored with them, only the name.' ), array( $all['forms']['label'], $all['forms']['description'] ) );
		$this->assertSame( array( 'Read the settings of Acme', 'These settings: Columns. Of others that are stored with them, only the name.' ), array( $all['settings']['label'], $all['settings']['description'] ) );
		$this->assertSame( array( 'Read the settings of Acme Pro', 'These settings: Note. Of others that are stored with them, only the name.' ), array( $all['plain']['label'], $all['plain']['description'] ) );
		$this->assertSame( array( 'My label', 'My description', 'My warning' ), array( $all['own']['label'], $all['own']['description'], $all['own']['warning'] ) );
		$this->assertSame(
			array(
				'label' => 'Columns',
				'name'  => 'acme_options.columns',
				'value' => 3,
			),
			$this->run_action( 'settings' )['fields'][0],
			'The agent gets both names.'
		);
	}

	public function test_other_texts_need_no_new_permission() {
		$hash = function ( array $options ) {
			$copy = clone $this->agent->registry();
			$copy->describe( 'same', array( 'options' => $options ) );

			return $copy->get( 'same' )['hash'];
		};

		$this->assertSame( $hash( array( 'a', 'b' => array( 'c' ) ) ), $hash( array( 'a' => 'One', 'b' => array( 'c' => 'Two' ) ) ) );
	}

	public function test_an_option_with_many_settings_gives_only_their_names_until_they_are_listed() {
		update_option( 'acme_options', array( 'columns' => 3, 'mail' => 'NOT-LISTED' ) );
		update_option( 'acme_json', '{"columns":3,"mail":"NOT-LISTED"}' );
		update_option( 'acme_order', array( 'name', 'date' ) );

		// It looks as if it reads one key.
		$this->describe( 'settings', array( 'options' => array( 'acme_options' => 'columns', 'acme_json', 'acme_order' ) ) );
		$result = $this->run_action( 'settings' );

		$this->assertSame( array( 'acme_order' => array( 'name', 'date' ) ), $this->values( $result ) );
		$this->assertSame( array( 'acme_options.columns', 'acme_options.mail', 'acme_json.columns', 'acme_json.mail' ), $result['not_shown'] );

		$id = $this->add_post( array(), array( '_acme_layout' => array( 'rows' => 2 ) ) );
		$this->add_forms( array( 'fields' => array( '_acme_layout' => 'Layout' ) ) );
		$this->assertSame( array( '_acme_layout' => array( 'rows' => 2 ) ), $this->values( $this->run_action( 'forms', array( 'id' => (string) $id ) )['objects'][0] ), 'A field of an object gives all of it.' );
	}

	public function test_a_prefix_finds_hooks_classes_and_templates() {
		$looked_for = function ( array $args ) {
			$this->agent->registry()->describe( 'code-' . md5( wp_json_encode( $args ) ), $args );

			return $this->run_action( 'code-' . md5( wp_json_encode( $args ) ) )['looked_for'];
		};

		$acme = array( 'hook: acme_', 'hook: acme/', 'word: .acme-', 'template: acme' );

		$this->assertSame( $acme, $looked_for( array( 'prefix' => 'acme' ) ) );
		$this->assertSame(
			array( 'hook: gk/acme/', 'hook: acme_', 'hook: acme/', 'hook: acme-pro_', 'hook: acme-pro/', 'word: AcmeForm', 'word: .acme-', 'word: .acme-pro-', 'template: acme', 'template: acme-pro' ),
			$looked_for(
				array(
					'prefix' => array( 'acme', 'acme-pro' ),
					'hooks'  => array( 'gk/acme/' ),
					'words'  => array( 'AcmeForm' ),
				)
			)
		);
	}

	public function test_can_read_can_be_a_function_and_an_add_on_can_add_to_it() {
		$runs = 0;

		add_filter(
			'trustedlogin/' . AgentSite::NS . '/agent/can_read',
			static function ( array $all ) {
				return $all + array(
					'add-on' => array( 'options' => array( 'acme_add_on' ) ),
				);
			}
		);
		$this->start_with(
			array(
				'can_read' => static function () use ( &$runs ) {
					++$runs;

					return array(
						'settings' => array( 'options' => array( 'acme_note' ) ),
					);
				},
			)
		);

		$all = $this->agent->registry()->all();

		$this->assertSame( array( 'settings', 'add-on' ), array_values( array_intersect( array( 'settings', 'add-on' ), array_keys( $all ) ) ) );
		$this->assertSame( array( 'Read the settings of Acme', 'Read the settings of this plugin' ), array( $all['settings']['label'], $all['add-on']['label'] ) );
		$this->assertSame( 1, $runs );
	}

	public function test_a_function_that_fails_does_not_stop_the_site() {
		$this->start_with(
			array(
				'can_read' => static function () {
					throw new Error( 'broken' );
				},
			)
		);

		$this->assertArrayHasKey( 'tl-environment', $this->agent->registry()->all() );
		$this->assertArrayHasKey( 'get-settings', $this->agent->registry()->all(), 'The actions the vendor wrote.' );
	}

	public function wrong_settings() {
		$settings = array( 'settings' => array( 'options' => array( 'acme_note' ) ) );

		return array(
			'a misspelled setting'      => array( array( 'can_raed' => $settings ), array() ),
			'a text'                    => array( array( 'can_read' => 'no_such_function' ), array() ),
			'a name of another plugin'  => array( array( 'can_read' => $settings ), array( 'settings' => array( 'options' => array( 'acme_other' ) ) ) ),
		);
	}

	/**
	 * @dataProvider wrong_settings
	 */
	public function test_a_wrong_setting_is_reported( array $settings, array $others ) {
		$this->setExpectedIncorrectUsage( 'agent/can_read' );
		add_filter(
			'trustedlogin/' . AgentSite::NS . '/agent/can_read',
			static function () use ( $others ) {
				return $others;
			},
			1
		);

		$this->start_with( $settings );
		$found = $this->agent->registry()->get( 'settings' );

		$this->assertSame( (bool) $others, (bool) $found );

		if ( $others ) {
			$this->assertStringContainsString( 'acme_other', $found['description'], 'The first one stays.' );
		}
	}

	/**
	 * The Grant page for what a vendor describes.
	 *
	 * @param array $can_read Setting.
	 *
	 * @return DOMXPath
	 */
	private function grant_page( array $can_read ) {
		$this->start_with( array( 'can_read' => $can_read ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		is_multisite() && grant_super_admin( get_current_user_id() );

		$page = new DOMDocument();
		$page->loadHTML( $this->agent->screen()->grant_option_html(), LIBXML_NOERROR );

		return new DOMXPath( $page );
	}

	/**
	 * Texts that a query finds.
	 *
	 * @param DOMXPath $page  Page.
	 * @param string   $query Query.
	 *
	 * @return string[]
	 */
	private function texts( DOMXPath $page, $query ) {
		return array_map(
			static function ( $node ) {
				return $node->nodeValue;
			},
			iterator_to_array( $page->query( $query ) )
		);
	}

	private function without_actions_of_tests( array $names ) {
		return array_values( preg_grep( '/^(?:get-settings$|sdk-test-)/', $names, PREG_GREP_INVERT ) );
	}

	public function test_the_page_has_one_warning_above_everything_that_can_be_personal() {
		$page  = $this->grant_page(
			array(
				'forms'       => array(
					'post_type' => 'acme_form',
					'fields'    => array( '_acme_layout' ),
				),
				'plain'       => array(
					'label'     => 'Plain settings',
					'options'   => array( 'acme_note' ),
					'sensitive' => false,
				),
				'own'         => array(
					'options' => array( 'acme_note' ),
					'warning' => 'My warning',
				),
				'custom-code' => array( 'prefix' => 'acme' ),
			)
		);
		$group = '//fieldset[@class="tl-agent-ops"]/fieldset[1]';

		$this->assertSame( array( 'tl-environment', 'tl-plugins' ), $this->without_actions_of_tests( $this->texts( $page, '//fieldset[@class="tl-agent-ops"]/ul//input/@value' ) ) );
		$this->assertSame(
			is_multisite() ? array( 'forms', 'plain', 'own', 'custom-code' ) : array( 'tl-site-health', 'tl-php-errors', 'forms', 'plain', 'own', 'custom-code', 'custom-code-source' ),
			$this->texts( $page, $group . '//input/@value' )
		);
		$this->assertSame( 0, $page->query( '//fieldset[@class="tl-agent-ops"]/fieldset//input[@checked]' )->length );
		$this->assertSame( 0, $page->query( '//fieldset[@class="tl-agent-ops"]/ul//input[not(@checked)]' )->length );

		// What is not in the details: the warning for all, what each one reads, how much code there is, and the warning that the vendor wrote.
		$this->assertSame(
			array(
				'Tick these only if Acme asks. Email and IP addresses, card numbers, and keys that are named as one or look random are removed. Names, phone numbers, addresses and passwords you chose yourself can stay.',
				'acme_form',
				'acme_note',
				'acme_note',
				'My warning',
				'Right now this matches 0 functions, 0 templates, 0 snippets.',
			),
			$this->texts( $page, $group . '//p[not(ancestor::details)]' )
		);
		$this->assertSame( 'Written by Acme', $this->texts( $page, '//fieldset[@class="tl-agent-ops"]/fieldset[2]/legend' )[0] );
		$this->assertSame( 'TrustedLogin cannot check what these read. Tick these only if Acme asks.', $this->texts( $page, '//fieldset[@class="tl-agent-ops"]/fieldset[2]/p' )[0] );
		$this->assertContains( 'get-settings', $this->texts( $page, '//fieldset[@class="tl-agent-ops"]/fieldset[2]//input/@value' ) );
		$this->assertSame( array( 'A list with titles, status and dates. Of each one also: _acme_layout.', 'The names in the database of everything it reads: _acme_layout' ), $this->texts( $page, '//li[.//input[@value="forms"]]/details/p' ), 'The shared warning is not said again.' );

		if ( ! is_multisite() ) {
			$this->assertStringContainsString( 'Code can hold keys and passwords.', implode( ' ', $this->texts( $page, '//li[.//input[@value="custom-code-source"]]/details/p' ) ) );
		}

		// Every box and the group name only texts that are on the page.
		foreach ( $page->query( '//*[@aria-describedby]' ) as $element ) {
			foreach ( explode( ' ', $element->getAttribute( 'aria-describedby' ) ) as $id ) {
				$this->assertSame( 1, $page->query( "//*[@id='{$id}']" )->length, $id );
			}
		}
	}

	public function test_the_page_has_every_name() {
		$names = array();

		for ( $i = 1; $i <= Fields::IN_SUMMARY + 1; $i++ ) {
			$names[ "acme_{$i}" ] = "Setting <b>{$i}</b>";
		}

		$page = $this->grant_page(
			array(
				'few'  => array( 'options' => array_slice( $names, 0, Fields::IN_SUMMARY ) ),
				'many' => array( 'options' => $names ),
				'own'  => array(
					'options'     => array( 'acme_1' => 'Color' ),
					'description' => 'Some settings.',
				),
			)
		);
		$read = function ( $name ) use ( $page ) {
			return $this->texts( $page, "//li[.//input[@value='{$name}']]/details/p" );
		};

		$all = array();

		foreach ( $names as $name => $text ) {
			$all[] = $name . ' (' . $text . ')';
		}

		$this->assertSame( 'The names in the database of everything it reads: ' . implode( ', ', $all ), $read( 'many' )[1] );
		$this->assertCount( 2, $read( 'few' ) );
		$this->assertSame( array( 'Some settings.', 'The names in the database of everything it reads: acme_1 (Color)' ), $read( 'own' ), 'A vendor can leave them out of its text.' );
		$this->assertSame( array( 'acme_1, acme_2, acme_3 and 28 more' ), $this->texts( $page, "//li[.//input[@value='many']]/p" ) );
	}

	public function test_the_page_says_when_a_function_of_the_vendor_gives_the_values() {
		$page = $this->grant_page(
			array(
				'orders' => array(
					'label'  => 'Orders',
					'fields' => array( 'state' ),
					'list'   => '__return_empty_array',
					'read'   => '__return_empty_array',
				),
			)
		);

		$this->assertContains( 'A function written by Acme gives the values. TrustedLogin cannot check where it takes them from.', $this->texts( $page, "//li[.//input[@value='orders']]/details/p" ) );
	}

	public function test_the_page_says_how_much_code_it_finds() {
		$this->use_theme(
			array(
				'functions.php' => "<?php\nadd_filter( 'acme_total', function ( \$total ) { return \$total; } );",
				'acme/a.php'    => 'a',
				'acme/b.php'    => 'b',
			)
		);

		$page = $this->grant_page( array( 'custom-code' => array( 'prefix' => 'acme' ) ) );

		$this->assertSame( array( 'Right now this matches 1 function, 2 templates, 0 snippets.' ), $this->texts( $page, "//li[.//input[@value='custom-code']]/p" ) );
	}

	public function test_the_page_has_no_warning_when_nothing_needs_it() {
		add_filter(
			'trustedlogin/acme-support/agent/builtin_operations',
			static function () {
				return array( 'tl-plugins' );
			}
		);

		$page = $this->grant_page( array() );

		$this->assertSame( array( 'tl-plugins' ), $this->without_actions_of_tests( $this->texts( $page, '//fieldset//li//input/@value' ) ) );
		$this->assertSame( array( 'The agent can only do what you tick here', 'Written by Acme' ), $this->texts( $page, '//legend' ) );
	}

	public function wrong_descriptions() {
		$objects  = array( 'post_type' => 'acme_form' );
		$settings = static function ( array $options ) {
			return array( 'options' => $options );
		};

		return array(
			'nothing'                  => array( array(), 'needs post_type, list, options or prefix' ),
			'a text'                   => array( 'acme_options', 'needs post_type, list, options or prefix' ),
			'two kinds'                => array( $objects + $settings( array( 'a' ) ), 'mixes objects and settings' ),
			'a misspelled part'        => array( $objects + array( 'field' => array( 'a' ) ), 'no use for `field`' ),
			'a part of another kind'   => array( $settings( array( 'a' ) ) + array( 'fields' => array( 'b' ) ), 'no use for `fields`' ),
			'a misspelled post type'   => array(
				array(
					'post_type' => 'acme_from',
					'fields'    => array( 'a' ),
				),
				'no post type `acme_from`',
			),
			'objects without a read'   => array(
				array(
					'label'  => 'x',
					'fields' => array( 'a' ),
					'list'   => '__return_empty_array',
				),
				'need a post_type',
			),
			'functions without label'  => array(
				array(
					'fields' => array( 'a' ),
					'list'   => '__return_empty_array',
					'read'   => '__return_empty_array',
				),
				'need a label',
			),
			'objects without fields'   => array( $objects, 'needs a list' ),
			'an empty name'            => array( $settings( array( '' ) ), 'Fields are names' ),
			'an empty part'            => array( $settings( array( 'a' => array() ) ), 'Fields are names' ),
			'an empty text'            => array( $settings( array( 'a' => ' ' ) ), 'Fields are names' ),
			'a value in the list'      => array( $settings( array( 'a' => 5 ) ), 'Fields are names' ),
			'too many names'           => array( $settings( range( 1, Fields::MAX_NAMES + 1 ) ), 'At most 300' ),
			'a read that is no code'   => array( $settings( array( 'a' ) ) + array( 'read' => 'no_such_function' ), 'must be a function' ),
			'only plugins to skip'     => array( array( 'skip_plugins' => array( 'acme' ) ), 'needs post_type' ),
			'hooks without a prefix'   => array( array( 'hooks' => array( 'acme_' ) ), 'needs a prefix' ),
			'every hook'               => array( array( 'prefix' => 'acme', 'hooks' => array( '' ) ), 'at least 4' ),
			'a hook that is too short' => array( array( 'prefix' => 'edd', 'hooks' => array( 'edd' ) ), 'at least 4' ),
			'a hook of others'         => array( array( 'prefix' => 'acme', 'hooks' => array( 'init' ) ), 'prefix in it' ),
			'a word of others'         => array( array( 'prefix' => 'acme', 'words' => array( 'function' ) ), 'prefix in it' ),
			'a word inside another'    => array( array( 'prefix' => 'acme', 'words' => array( 'acmeology' ) ), 'prefix in it' ),
			'a folder of others'       => array( array( 'prefix' => 'acme', 'templates' => array( 'templates' ) ), 'prefix in it' ),
			'a word of WordPress'      => array( array( 'prefix' => 'admin' ), 'too common' ),
			'two words of WordPress'   => array( array( 'prefix' => 'wp_enqueue' ), 'too common' ),
			'a word of PHP'            => array( array( 'prefix' => 'function' ), 'too common' ),
			'a prefix too short'       => array( array( 'prefix' => 'wp' ), 'at least 3' ),
			'a prefix with its sign'   => array( array( 'prefix' => 'acme_' ), 'at least 3' ),
			'a word with a space'      => array( array( 'prefix' => 'acme', 'words' => array( 'a b c' ) ), 'no spaces' ),
			'a folder above the theme' => array( array( 'prefix' => 'acme', 'templates' => array( '../../uploads' ) ), 'path in the theme' ),
			'the theme itself'         => array( array( 'prefix' => 'acme', 'templates' => array( '.' ) ), 'path in the theme' ),
			'every plugin'             => array(
				array(
					'prefix'       => 'acme',
					'skip_plugins' => array( '*' ),
				),
				'name of its folder',
			),
			'reading code ticked'      => array(
				array(
					'prefix' => 'acme',
					'code'   => array( 'sensitive' => false ),
				),
				'code is true, false, or a list',
			),
		);
	}

	/**
	 * @dataProvider wrong_descriptions
	 */
	public function test_a_wrong_description_is_refused_and_says_why( $args, $reason ) {
		$this->setExpectedIncorrectUsage( 'TrustedLogin\Agent\Registry::register' );

		$added = $this->describe( 'wrong', $args );

		$this->assertWPError( $added );
		$this->assertStringContainsString( $reason, $added->get_error_message() );
		$this->assertNull( $this->agent->registry()->get( 'wrong' ) );
		$this->assertSame( $added, $this->agent->registry()->errors()['wrong'] );
	}

	/**
	 * Makes a theme with custom code and turns it on.
	 *
	 * @param array $files Text by name.
	 */
	private function use_theme( array $files ) {
		$this->theme = $this->make_folder( wp_normalize_path( realpath( sys_get_temp_dir() ) ) . '/tl-agent-theme-' . strtolower( wp_generate_password( 12, false ) ) );

		foreach ( $files as $name => $text ) {
			wp_mkdir_p( dirname( "{$this->theme}/{$name}" ) );
			file_put_contents( "{$this->theme}/{$name}", $text );
		}

		foreach ( array( 'stylesheet_directory', 'template_directory' ) as $filter ) {
			add_filter(
				$filter,
				function () {
					return $this->theme;
				}
			);
		}

		if ( isset( $files['functions.php'] ) ) {
			include $this->theme . '/functions.php';
		}
	}

	private function add_code( array $args = array() ) {
		$this->assertTrue(
			$this->describe(
				'custom-code',
				$args + array(
					'prefix' => 'acme',
					'words'  => array( 'AcmeForm' ),
				)
			)
		);
	}

	public function test_lists_functions_and_templates_of_the_theme() {
		$this->use_theme(
			array(
				'functions.php'       => "<?php\n\$other = 'NOT-LISTED';\nadd_filter( 'acme_total', function ( \$total ) {\n\t\$token = 'NOT-SHOWN';\n\treturn \$total * 2;\n}, 20 );\nadd_filter( 'acme_open', '__return_false' );\nadd_filter( 'acme_title', 'strtoupper' );\n// add_filter( 'acme_total', '__return_zero' );\nadd_filter( 'acme_total_5', '__return_zero' );\nadd_filter( 'other_hook', 'strtoupper' );\n",
				'acme/list/row.php'   => '<?php /* row */ ?><p>Row</p>',
				'acme/notes.txt'      => 'NOT-LISTED',
				'other/not-this.php'  => 'NOT-LISTED',
				'acme-other/this.php' => 'NOT-LISTED',
			)
		);

		symlink( __FILE__, $this->theme . '/acme/link.php' );

		// The vendor adds these itself. Nothing says that the customer did.
		add_filter( 'acme_built_in', '__return_true' );
		add_filter( 'acme_total', '__return_zero' );
		// Its file would run when PHP looks for the class.
		$loaded   = array();
		$autoload = static function ( $name ) use ( &$loaded ) {
			$loaded[] = $name;
		};
		spl_autoload_register( $autoload );
		add_filter( 'acme_not_loaded', array( 'Acme_Class_That_Is_Not_Loaded', 'run' ) );
		add_filter( 'acme_not_loaded', 'Acme_Class_That_Is_Not_Loaded::run' );
		add_filter( 'acme_built_in', 'esc_html' );
		// A function in a folder that is no plugin and no theme. The tests can run from the plugin folder.
		$elsewhere = $this->make_folder( $this->theme . '-elsewhere' );
		$class     = 'Acme_Elsewhere_' . wp_generate_password( 8, false );
		file_put_contents( $elsewhere . '/run.php', "<?php class {$class} { public static function run() {} }" );
		include $elsewhere . '/run.php';
		add_filter( 'acme_elsewhere', array( $class, 'run' ) );

		$this->add_code();

		$result    = $this->run_action( 'custom-code' );
		$functions = array();

		spl_autoload_unregister( $autoload );
		$this->assertNotContains( 'Acme_Class_That_Is_Not_Loaded', $loaded );

		foreach ( $result['functions'] as $function ) {
			$functions[ $function['hook'] ] = array( $function['function'], $function['priority'], $function['from'], basename( $function['file'] ), $function['line'], $function['readable'] );
		}

		$can_read = ! is_multisite();

		$this->assertSame( array( '{closure}', '20', 'theme', 'functions.php', 3, $can_read ), $functions['acme_total'] );
		$this->assertSame( array( '__return_false', '10', 'theme', 'functions.php', 7, $can_read ), $functions['acme_open'], 'The line that adds it.' );
		$this->assertSame( array( 'strtoupper', '10', 'theme', 'functions.php', 8, $can_read ), $functions['acme_title'] );
		$this->assertSame( array( $class . '::run', false ), array( $functions['acme_elsewhere'][0], $functions['acme_elsewhere'][5] ) );
		$this->assertSame( array( 'acme_total', 'acme_open', 'acme_title', 'acme_total_5', 'acme_elsewhere' ), array_keys( $functions ) );
		$this->assertCount( 5, $result['functions'], 'Not one that only a line that is turned off adds.' );
		$this->assertSame( array( 'row.php' ), array_map( 'basename', array_column( $result['templates'], 'file' ) ) );
		$this->assertSame( array( 'hook: acme_', 'hook: acme/', 'word: AcmeForm', 'word: .acme-', 'template: acme' ), $result['looked_for'] );

		foreach ( array_merge( $result['functions'], $result['templates'] ) as $item ) {
			$this->assertMatchesRegularExpression( '/^c[0-9a-f]{12}$/D', $item['id'], 'PHP would make a number of an ID with only digits.' );
		}

		$this->assertDoesNotMatchRegularExpression( '/NOT-LISTED|NOT-SHOWN/', wp_json_encode( $result ) );
		$this->assertStringNotContainsString( dirname( $this->theme ), stripslashes( wp_json_encode( $result ) ), 'No folder of the server.' );

		if ( ! $can_read ) {
			return;
		}

		$ids  = array_merge( array_column( $result['functions'], 'id', 'hook' ), array( 'template' => $result['templates'][0]['id'] ) );
		$read = function ( $id ) {
			return $this->run_action( 'custom-code-source', array( 'ids' => array( $id ) ) )['code'][0];
		};

		$this->assertSame( "add_filter( 'acme_total', function ( \$total ) {\n\t\$token = [redacted];\n\treturn \$total * 2;\n}, 20 );\n", $read( $ids['acme_total'] )['text'], 'Only the function, and without its key.' );
		$this->assertSame( "add_filter( 'acme_open', '__return_false' );\n", $read( $ids['acme_open'] )['text'] );
		$this->assertSame( array( '<?php /* row */ ?><p>Row</p>', 'php', 'acme/list/row.php' ), array( $read( $ids['template'] )['text'], $read( $ids['template'] )['language'], $read( $ids['template'] )['title'] ) );
		$this->assertSame( array( false, '' ), array( $read( $ids['acme_elsewhere'] )['found'], $read( $ids['acme_elsewhere'] )['text'] ), 'Listed, but its code is not read.' );
		$this->assertSame( array( '', false, '' ), array( $read( 'functions.php' )['id'], $read( 'functions.php' )['found'], $read( '../../wp-config.php' )['text'] ), 'An agent can\'t name a file.' );
	}

	public function test_a_template_folder_that_leads_out_of_the_theme_is_left_out() {
		$this->use_theme( array( 'acme/row.php' => 'row' ) );
		$theme     = $this->theme;
		$elsewhere = $this->make_folder( $theme . '-elsewhere' );
		mkdir( $elsewhere . '/sub' );
		file_put_contents( $elsewhere . '/other.php', 'NOT-LISTED' );
		file_put_contents( $elsewhere . '/sub/other.php', 'NOT-LISTED' );
		symlink( $elsewhere, $theme . '/acme-linked' );
		symlink( $theme . '/acme', $theme . '/acme-inside' );

		// The theme itself can be a link, as it is for many developers.
		$this->theme = $theme . '-link';
		symlink( $theme, $this->theme );

		try {
			$this->add_code( array( 'templates' => array( 'acme-linked', 'acme-linked/sub', 'acme-inside' ) ) );
			$files = array_column( $this->run_action( 'custom-code' )['templates'], 'file' );
		} finally {
			unlink( $this->theme );
		}

		$this->assertSame( array( 'acme-inside/row.php', 'acme/row.php' ), array_map( static function ( $file ) {
			return implode( '/', array_slice( explode( '/', $file ), -2 ) );
		}, $files ) );
	}

	public function test_skips_the_plugins_of_the_vendor() {
		$folder = $this->make_folder( WP_PLUGIN_DIR . '/acme-extra-' . strtolower( wp_generate_password( 8, false ) ) );

		file_put_contents( $folder . '/extra.php', "<?php\nadd_filter( 'acme_total', function ( \$total ) { return \$total; } );" );
		include $folder . '/extra.php';

		$this->add_code();
		$this->describe(
			'without-extras',
			array(
				'prefix'       => 'acme',
				'skip_plugins' => array( 'acme-extra-*' ),
			)
		);

		$listed  = $this->run_action( 'custom-code' )['functions'];
		$skipped = $this->run_action( 'without-extras' )['functions'];

		$this->assertSame( array( array( 'plugin', basename( $folder ), false ) ), array( array( $listed[0]['from'], $listed[0]['name'], $listed[0]['readable'] ) ), 'The code of another plugin is not read.' );
		$this->assertCount( 1, $listed );
		$this->assertSame( array(), $skipped );
	}

	/**
	 * Saves a snippet in each plugin the way the plugin does.
	 *
	 * @param string $code Code of each.
	 */
	private function add_snippets( $code ) {
		global $wpdb;

		foreach ( array( 'CODE_SNIPPETS_VERSION', 'WPCODE_VERSION', 'WINP_PLUGIN_VERSION', 'FLUENT_SNIPPETS_PLUGIN_VERSION' ) as $constant ) {
			defined( $constant ) || define( $constant, '1.0' );
		}

		class_exists( 'GWiz_GF_Code_Chest', false ) || eval( 'class GWiz_GF_Code_Chest {}' );

		$wpdb->query( "CREATE TABLE {$wpdb->prefix}snippets (id bigint PRIMARY KEY AUTO_INCREMENT, name tinytext, code longtext, scope varchar(15), active tinyint)" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}gf_form (id int PRIMARY KEY, title varchar(150))" );
		$wpdb->query( "CREATE TABLE {$wpdb->prefix}gf_addon_feed (id int PRIMARY KEY, form_id int, addon_slug varchar(50), meta longtext)" );

		foreach ( array( array( 'In Code Snippets', $code, 'admin', 1 ), array( 'Turned off', $code, 'global', 0 ), array( 'A condition', $code, 'condition', 1 ), array( 'Others', "add_filter( 'other', 'NOT-LISTED' );", 'global', 1 ), array( 'Style', '.acme-row { color: red; }', 'site-css', 1 ) ) as $row ) {
			$wpdb->insert( "{$wpdb->prefix}snippets", array_combine( array( 'name', 'code', 'scope', 'active' ), $row ) );
		}

		$wpdb->insert(
			"{$wpdb->prefix}gf_form",
			array(
				'id'    => 5,
				'title' => 'Contact form',
			)
		);
		$wpdb->insert(
			"{$wpdb->prefix}gf_addon_feed",
			array(
				'id'         => 9,
				'form_id'    => 5,
				'addon_slug' => 'gf-code-chest',
				'meta'       => wp_json_encode(
					array(
						'code_chest_js'  => "new AcmeForm( &#039;a&#039; );\nvar apiToken = 'NOT-SHOWN';",
						'code_chest_css' => '.other { color: red; }',
					)
				),
			)
		);

		register_taxonomy( 'wpcode_type', 'wpcode' );
		register_taxonomy( 'wpcode_location', 'wpcode' );

		foreach ( array( 'publish' => 'In WPCode', 'draft' => 'Turned off' ) as $status => $title ) {
			$id = $this->add_post(
				array(
					'post_type'    => 'wpcode',
					'post_status'  => $status,
					'post_title'   => $title,
					'post_content' => $code,
				)
			);
			wp_set_object_terms( $id, 'php', 'wpcode_type' );
			wp_set_object_terms( $id, 'everywhere', 'wpcode_location' );
		}

		foreach ( array( array( 'In Woody', '1', $code, '' ), array( 'In old Woody', '1', '', $code ), array( 'Turned off', '0', $code, '' ) ) as $snippet ) {
			$this->add_post(
				array(
					'post_type'    => 'wbcr-snippets',
					'post_title'   => $snippet[0],
					'post_content' => $snippet[2],
				),
				array(
					'wbcr_inp_snippet_activate' => $snippet[1],
					'wbcr_inp_snippet_code'     => $snippet[3],
					'wbcr_inp_snippet_type'     => 'php',
					'wbcr_inp_snippet_scope'    => 'evrywhere',
				)
			);
		}

		$folder = $this->make_folder( WP_CONTENT_DIR . '/fluent-snippet-storage' );
		file_put_contents( $folder . '/index.php', '<?php return array( "secret_key" => "NOT-LISTED acme_" );' );

		foreach ( array( 'published' => 'In FluentSnippets', 'draft' => 'Turned off' ) as $status => $title ) {
			file_put_contents( "{$folder}/{$status}.php", "<?php\n// <Internal Doc Start>\n/*\n*\n* @description: \n* @name: {$title}\n* @type: PHP\n* @status: {$status}\n* @run_at: all\n*/\n?>\n<?php if (!defined(\"ABSPATH\")) { return;} // <Internal Doc End> ?>\n<?php\n{$code}" );
		}

		$this->add_post(
			array(
				'post_type'    => 'custom_css',
				'post_title'   => get_stylesheet(),
				'post_name'    => get_stylesheet(),
				'post_content' => 'div.acme-form { margin: 0; }',
			)
		);
	}

	public function test_finds_active_snippets_that_name_the_plugin() {
		$code = "add_filter( 'acme_total', function ( \$total ) {\n\t\$secret = 'NOT-SHOWN';\n\treturn 0;\n} );";

		$this->add_snippets( $code );
		$this->add_code();

		$result   = $this->run_action( 'custom-code' );
		$snippets = array();

		foreach ( $result['snippets'] as $snippet ) {
			$snippets[ $snippet['title'] ] = array( $snippet['plugin'], $snippet['language'], $snippet['runs'], $snippet['names'] );
		}

		ksort( $snippets );

		$this->assertSame(
			// FluentSnippets has one folder for a whole network, so it would show the snippets of other sites.
			array_diff_key( array(
				'Additional CSS'    => array( 'WordPress', 'css', 'everywhere', array( '.acme-form' ) ),
				'Contact form'      => array( 'Gravity Forms Code Chest', 'js', 'form 5', array( 'AcmeForm' ) ),
				'In Code Snippets'  => array( 'Code Snippets', 'php', 'admin', array( 'acme_total' ) ),
				'In FluentSnippets' => array( 'FluentSnippets', 'php', 'all', array( 'acme_total' ) ),
				'In WPCode'         => array( 'WPCode', 'php', 'everywhere', array( 'acme_total' ) ),
				'In Woody'          => array( 'Woody Code Snippets', 'php', 'evrywhere', array( 'acme_total' ) ),
				'In old Woody'      => array( 'Woody Code Snippets', 'php', 'evrywhere', array( 'acme_total' ) ),
				'Style'             => array( 'Code Snippets', 'css', 'site-css', array( '.acme-row' ) ),
			), is_multisite() ? array( 'In FluentSnippets' => 1 ) : array() ),
			$snippets
		);
		$this->assertDoesNotMatchRegularExpression( '/NOT-LISTED|NOT-SHOWN/', wp_json_encode( $result ) );

		if ( is_multisite() ) {
			$this->assertSame( array( false ), array_values( array_unique( array_column( $result['snippets'], 'readable' ) ) ) );
			return;
		}

		$read = $this->run_action( 'custom-code-source', array( 'ids' => array_column( $result['snippets'], 'id' ) ) )['code'];
		$text = array_column( $read, 'text', 'title' );

		$this->assertSame( array( true ), array_values( array_unique( array_column( $read, 'found' ) ) ) );

		foreach ( array( 'In Code Snippets', 'In WPCode', 'In Woody', 'In old Woody' ) as $title ) {
			$this->assertSame( str_replace( "'NOT-SHOWN'", '[redacted]', $code ), $text[ $title ], $title );
		}

		$this->assertSame( "<?php\n" . str_replace( "'NOT-SHOWN'", '[redacted]', $code ), $text['In FluentSnippets'], 'Without the notes of the plugin.' );
		$this->assertSame( "new AcmeForm( 'a' );\nvar apiToken = [redacted];", $text['Contact form'] );
		$this->assertSame( 'div.acme-form { margin: 0; }', $text['Additional CSS'] );
	}

	public function test_a_function_from_a_snippet_names_the_plugin_that_runs_it() {
		$folder = $this->make_folder( WP_PLUGIN_DIR . '/insert-headers-and-footers' );
		file_put_contents( $folder . '/run.php', '<?php eval( "add_filter( \'acme_total\', function () { return 0; } );" );' );
		include $folder . '/run.php';

		$storage = $this->make_folder( WP_CONTENT_DIR . '/fluent-snippet-storage' );
		file_put_contents( $storage . '/one.php', '<?php add_filter( "acme_title", function () { return ""; } );' );
		include $storage . '/one.php';

		$this->add_code();
		$functions = $this->run_action( 'custom-code' )['functions'];

		$this->assertSame( array( 'acme_total' => 'WPCode', 'acme_title' => 'FluentSnippets' ), array_column( $functions, 'name', 'hook' ) );
		$this->assertSame( array( 'snippet' ), array_values( array_unique( array_column( $functions, 'from' ) ) ) );
		$this->assertSame( array( false ), array_values( array_unique( array_column( $functions, 'readable' ) ) ), 'The snippet itself is in the list of snippets.' );
	}

	public function test_a_hook_name_inside_a_longer_word_does_not_count() {
		global $wpdb;

		$this->add_snippets( "add_filter( 'my_acme_total', 'x' );" );
		$wpdb->query( "DELETE FROM {$wpdb->prefix}snippets WHERE name = 'Style'" );
		$this->add_code( array( 'words' => array() ) );

		$names = array_unique( array_merge( array(), ...array_column( $this->run_action( 'custom-code' )['snippets'], 'names' ) ) );

		$this->assertSame( array( '.acme-form' ), array_values( $names ), 'Only the class in the CSS.' );
	}

	public function test_long_code_is_cut_and_the_rest_is_left_out() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'Code is not read on a network.' );
		}

		$files = array();

		for ( $i = 0; $i < CustomCode::READ_LIMIT; $i++ ) {
			$files[ "acme/{$i}.php" ] = str_repeat( "echo 'line';\n", 5000 );
		}

		$this->use_theme( $files );
		$this->add_code();

		$ids  = array_column( $this->run_action( 'custom-code' )['templates'], 'id' );
		$read = $this->run_action( 'custom-code-source', array( 'ids' => $ids ) )['code'];
		$with = array_filter( array_column( $read, 'text' ) );

		$this->assertSame( array( true ), array_values( array_unique( array_column( $read, 'truncated' ) ) ) );
		$this->assertStringEndsWith( "echo 'line';", $with[0] );
		$this->assertGreaterThan( 2, count( $with ) );
		$this->assertLessThan( CustomCode::READ_LIMIT, count( $with ) );

		$report = ( new OperationCheck( $this->client->agent(), array( $this->theme ) ) )->run( 'custom-code-source', array( 'ids' => array_merge( $ids, array( 'one-more' ) ) ) );

		$this->assertSame( 'invalid_input', $report['error'] );
	}
}
