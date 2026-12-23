<?php
/**
 * The actions the SDK makes from what a vendor describes: its objects, its
 * settings, and custom code that changes the plugin.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\CustomCode;
use TrustedLogin\Agent\Fields;
use TrustedLogin\Agent\OperationCheck;
use TrustedLogin\Agent\Registrar;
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

	public function tearDown(): void {
		global $wpdb;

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

	private function registrar(): Registrar {
		return new Registrar( $this->agent->registry() );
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
		return $this->registrar()->add_objects(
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
			$this->registrar()->add_objects(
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
			$this->registrar()->add_settings(
				'settings',
				array(
					'label'  => 'Look at settings',
					'fields' => array( 'acme_note', 'acme_missing', 'acme_options' => array( 'cache', 'columns', 'webhook', 'credentials' => array( 'live', 'status' ), 'license_status', 'license_key', 'license_data' ) ),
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

		$this->registrar()->add_settings(
			'own-settings',
			array(
				'label'  => 'Look at settings',
				'fields' => array( 'currency' ),
				'read'   => static function () {
					return array(
						'currency' => 'EUR',
						'other'    => 'NOT-LISTED',
					);
				},
			)
		);

		$this->assertSame( array( 'currency' => 'EUR' ), $this->values( $this->run_action( 'own-settings' ) ) );
	}

	public function test_too_much_is_left_out_and_said() {
		update_option( 'acme_large', array_fill( 0, 60, str_repeat( 'word ', 750 ) ) );
		update_option( 'acme_small', 'small' );
		update_option( 'acme_many', array_fill_keys( array_map( 'strval', range( 1000, 1000 + Fields::MAX_NOT_SHOWN ) ), 1 ) );
		update_option( 'acme_deep', json_decode( str_repeat( '[', 20 ) . '"deep"' . str_repeat( ']', 20 ), true ) );

		$add = function ( $name, array $fields ) {
			$this->registrar()->add_settings(
				$name,
				array(
					'label'  => 'Settings',
					'fields' => $fields,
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
		$read = ( new Fields( array( 'a', 'b' ) ) )->read( '__return_empty_string', 0 );

		$this->assertSame( array( array(), true ), array( $read['fields'], $read['truncated'] ) );
	}

	public function test_a_longer_list_needs_a_new_permission() {
		$hash = function ( callable $add ) {
			$copy = clone $this->agent->registry();

			$this->assertTrue( $add( new Registrar( $copy ), 'same' ) );

			return $copy->get( 'same' )['hash'];
		};

		$settings = static function ( array $fields ) {
			return static function ( Registrar $registrar, $name ) use ( $fields ) {
				return $registrar->add_settings(
					$name,
					array(
						'label'  => 'Settings',
						'fields' => $fields,
					)
				);
			};
		};
		$objects  = static function ( $type ) {
			return static function ( Registrar $registrar, $name ) use ( $type ) {
				return $registrar->add_objects(
					$name,
					array(
						'label'     => 'Objects',
						'post_type' => $type,
						'fields'    => array( 'a' ),
					)
				);
			};
		};
		$code     = static function ( array $args ) {
			return static function ( Registrar $registrar, $name ) use ( $args ) {
				return $registrar->add_custom_code( $name, $args );
			};
		};

		$this->assertSame( $hash( $settings( array( 'a' ) ) ), $hash( $settings( array( 'a' ) ) ) );
		$this->assertNotSame( $hash( $settings( array( 'a' ) ) ), $hash( $settings( array( 'a', 'b' ) ) ) );
		$this->assertNotSame( $hash( $settings( array( 'a' => array( 'x' ) ) ) ), $hash( $settings( array( 'a' => array( 'x', 'y' ) ) ) ) );
		$this->assertNotSame( $hash( $objects( 'acme_form' ) ), $hash( $objects( 'page' ) ) );

		$searches = array(
			array( 'hooks' => array( 'acme' ) ),
			array( 'hooks' => array( 'acme', 'gform_' ) ),
			// The same word finds something else as a hook, as a word and as a folder.
			array( 'words' => array( 'acme' ) ),
			array( 'templates' => array( 'acme' ) ),
			array(
				'hooks'     => array( 'acme' ),
				'templates' => array( 'acme' ),
			),
			array(
				'hooks'        => array( 'acme' ),
				'skip_plugins' => array( 'acme-*' ),
			),
		);

		$this->assertCount( count( $searches ), array_unique( array_map( $hash, array_map( $code, $searches ) ) ) );
	}

	public function test_every_action_starts_unticked_unless_the_vendor_says_otherwise() {
		$this->add_forms();
		$this->add_forms_as( 'open-forms', array( 'sensitive' => false ) );
		$this->registrar()->add_custom_code(
			'custom-code',
			array(
				'hooks'     => array( 'acme_' ),
				'sensitive' => false,
				'read'      => array(
					'label'     => 'Read it',
					'sensitive' => false,
				),
			)
		);

		$all = $this->agent->registry()->all();

		$this->assertTrue( $all['forms']['sensitive'] );
		$this->assertStringContainsString( 'post_name, _acme_layout, _acme_form.rules, _acme_form.mail.subject', $all['forms']['description'] );
		$this->assertNotSame( '', $all['forms']['warning'] );
		$this->assertFalse( $all['open-forms']['sensitive'] );
		$this->assertFalse( $all['custom-code']['sensitive'] );
		$this->assertSame( ! is_multisite(), isset( $all['custom-code-source'] ), 'Code is not read on a network.' );

		if ( ! is_multisite() ) {
			$this->assertSame( array( 'Read it', true ), array( $all['custom-code-source']['label'], $all['custom-code-source']['sensitive'] ), 'Reading code is always sensitive.' );
		}
	}

	private function add_forms_as( $name, array $changes ) {
		$this->registrar()->add_objects(
			$name,
			$changes + array(
				'label'     => 'Forms',
				'post_type' => 'acme_form',
				'fields'    => array_map( 'strval', range( 100, 138 ) ),
			)
		);

		$this->assertStringContainsString( '129 and 9 more', $this->agent->registry()->get( $name )['description'] );
	}

	public function test_the_descriptions_in_the_guide_work() {
		$guide = file_get_contents( dirname( __DIR__ ) . '/docs/agent-access.md' );

		$this->assertSame( 1, preg_match( "/## Describe your plugin.*?```php\n(add_action\(.*?)```/s", $guide, $match ) );

		$ns = \TrustedLogin\Tests\Helpers\AgentSite::NS;
		eval( str_replace( 'trustedlogin/pro-block-builder/', "trustedlogin/{$ns}/", $match[1] ) );

		$this->client = \TrustedLogin\Tests\Helpers\AgentSite::start();
		$this->agent  = \TrustedLogin\Tests\Helpers\AgentSite::agent();

		$names = array( 'templates', 'settings', 'custom-code', 'custom-code-source' );
		$names = is_multisite() ? array_slice( $names, 0, 3 ) : $names;

		$this->assertSame( $names, array_values( array_intersect( $names, array_keys( $this->agent->registry()->all() ) ) ) );
		$this->assertSame( array(), $this->agent->registry()->errors() );
		$this->assertSame( array(), $this->run_action( 'templates' )['objects'] );
		$this->assertContains( 'pbb_settings.columns', array_column( $this->run_action( 'settings' )['fields'], 'name' ) );
		$this->assertContains( 'hook: pbb_', $this->run_action( 'custom-code' )['looked_for'] );
	}

	public function wrong_descriptions() {
		$label = array( 'label' => 'x' );

		return array(
			'objects without a type'   => array( 'add_objects', $label + array( 'fields' => array( 'a' ) ), 'need a post_type' ),
			'objects without a read'   => array( 'add_objects', $label + array( 'fields' => array( 'a' ), 'list' => '__return_empty_array' ), 'need a post_type' ),
			'objects without fields'   => array( 'add_objects', $label + array( 'post_type' => 'a' ), 'needs a list' ),
			'an empty name'            => array( 'add_settings', $label + array( 'fields' => array( '' ) ), 'Fields are names' ),
			'an empty part'            => array( 'add_settings', $label + array( 'fields' => array( 'a' => array() ) ), 'Fields are names' ),
			'a value in the list'      => array( 'add_settings', $label + array( 'fields' => array( 'a' => 'b' ) ), 'Fields are names' ),
			'too many names'           => array( 'add_settings', $label + array( 'fields' => range( 1, Fields::MAX_NAMES + 1 ) ), 'At most 300' ),
			'a read that is no code'   => array( 'add_settings', $label + array( 'fields' => array( 'a' ), 'read' => 'no_such_function' ), 'must be a function' ),
			'no label'                 => array( 'add_settings', array( 'fields' => array( 'a' ) ), 'need a label' ),
			'nothing to look for'      => array( 'add_custom_code', array( 'skip_plugins' => array( 'acme' ) ), 'needs hooks' ),
			'every hook'               => array( 'add_custom_code', array( 'hooks' => array( '' ) ), 'at least 3' ),
			'a hook that is too short' => array( 'add_custom_code', array( 'hooks' => array( 'wp' ) ), 'at least 3' ),
			'a word with a space'      => array( 'add_custom_code', array( 'words' => array( 'a b c' ) ), 'no spaces' ),
			'a folder above the theme' => array( 'add_custom_code', array( 'templates' => array( '../../uploads' ) ), 'path in the theme' ),
			'the theme itself'         => array( 'add_custom_code', array( 'templates' => array( '.' ) ), 'path in the theme' ),
			'every plugin'             => array( 'add_custom_code', array( 'hooks' => array( 'acme_' ), 'skip_plugins' => array( '*' ) ), 'name of its folder' ),
		);
	}

	/**
	 * @dataProvider wrong_descriptions
	 */
	public function test_a_wrong_description_is_refused_and_says_why( $method, array $args, $reason ) {
		$this->setExpectedIncorrectUsage( 'TrustedLogin\Agent\Registry::register' );

		$added = $this->registrar()->$method( 'wrong', $args );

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
			$this->registrar()->add_custom_code(
				'custom-code',
				$args + array(
					'hooks'     => array( 'acme_' ),
					'words'     => array( '.acme-', 'AcmeForm' ),
					'templates' => array( 'acme' ),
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
		$this->assertSame( array( 'hook: acme_', 'word: .acme-', 'word: AcmeForm', 'template: acme' ), $result['looked_for'] );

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

	public function test_skips_the_plugins_of_the_vendor() {
		$folder = $this->make_folder( WP_PLUGIN_DIR . '/acme-extra-' . strtolower( wp_generate_password( 8, false ) ) );

		file_put_contents( $folder . '/extra.php', "<?php\nadd_filter( 'acme_total', function ( \$total ) { return \$total; } );" );
		include $folder . '/extra.php';

		$this->add_code();
		$this->registrar()->add_custom_code(
			'without-extras',
			array(
				'hooks'        => array( 'acme_' ),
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
			array(
				'Additional CSS'    => array( 'WordPress', 'css', 'everywhere', array( '.acme-form' ) ),
				'Contact form'      => array( 'Gravity Forms Code Chest', 'js', 'form 5', array( 'AcmeForm' ) ),
				'In Code Snippets'  => array( 'Code Snippets', 'php', 'admin', array( 'acme_total' ) ),
				'In FluentSnippets' => array( 'FluentSnippets', 'php', 'all', array( 'acme_total' ) ),
				'In WPCode'         => array( 'WPCode', 'php', 'everywhere', array( 'acme_total' ) ),
				'In Woody'          => array( 'Woody Code Snippets', 'php', 'evrywhere', array( 'acme_total' ) ),
				'In old Woody'      => array( 'Woody Code Snippets', 'php', 'evrywhere', array( 'acme_total' ) ),
				'Style'             => array( 'Code Snippets', 'css', 'site-css', array( '.acme-row' ) ),
			),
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

		$this->assertSame( array(), $this->run_action( 'custom-code' )['snippets'] );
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
