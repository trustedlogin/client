<?php
/**
 * What tl-site-health returns of WordPress's Site Health report, and what it removes from it.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Grant;
use TrustedLogin\Agent\LogCleaner;
use TrustedLogin\Agent\Registry;
use TrustedLogin\Agent\SiteHealth;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Runs the operation through the same guard as the route.
 *
 * @group agent
 */
class TrustedLoginAgentSiteHealthTest extends AgentTestCase {

	public function setUp(): void {
		parent::setUp();

		if ( is_multisite() && 'test_is_not_offered_on_a_network' !== $this->getName( false ) ) {
			$this->markTestSkipped( 'tl-site-health is offered only on a single site.' );
		}
	}

	/**
	 * Runs the operation inside the guard.
	 *
	 * @return array
	 */
	private function run_report() {
		$operation = $this->agent->registry()->get( 'tl-site-health' );
		$grant     = new Grant(
			array(
				'id'         => str_repeat( 'a', 32 ),
				'blog_id'    => 1,
				'reference'  => 'x',
				'operations' => '{}',
				'expires_at' => time() + 60,
			)
		);

		wp_set_current_user( 0 );

		return $this->agent->run_operation( $operation, $grant, Registry::prepare_input( $operation, array() ) );
	}

	/**
	 * The fields of a section.
	 *
	 * @param array  $result Result of the operation.
	 * @param string $id     Section.
	 *
	 * @return array<string, string>|null Null when the section is not in the report.
	 */
	private function section( array $result, $id ) {
		$this->assertTrue( $result['ok'], $result['error'] ?? '' );

		foreach ( json_decode( $result['json'], true )['sections'] as $section ) {
			if ( $id === $section['id'] ) {
				return wp_list_pluck( $section['fields'], 'value', 'name' );
			}
		}

		return null;
	}

	/**
	 * Adds a section as a plugin does.
	 *
	 * @param array $fields  Values by name, or whole fields.
	 * @param array $section Changes to the section.
	 */
	private function add_section( array $fields, array $section = array() ) {
		add_filter(
			'debug_information',
			static function ( $info ) use ( $fields, $section ) {
				foreach ( $fields as $name => $field ) {
					$is_field        = is_array( $field ) && isset( $field['value'] );
					$fields[ $name ] = $is_field ? $field : array(
						'label' => 'A label',
						'value' => $field,
					);
				}

				$info['acme'] = array_merge(
					array(
						'label'  => 'Acme',
						'fields' => $fields,
					),
					$section
				);

				return $info;
			}
		);
	}

	public function test_is_not_offered_on_a_network() {
		$operation = $this->agent->registry()->get( 'tl-site-health' );

		if ( is_multisite() ) {
			$this->assertNull( $operation, 'WordPress shows the report of a network only to its super admins.' );

			return;
		}

		$this->assertTrue( $operation['sensitive'], 'The customer has to tick it.' );
	}

	public function test_returns_the_report_of_wordpress_without_its_private_fields() {
		global $wpdb;

		$result = $this->run_report();
		$ids    = wp_list_pluck( json_decode( $result['json'], true )['sections'], 'id' );

		foreach ( array( 'wp-core', 'wp-paths-sizes', 'wp-active-theme', 'wp-plugins-inactive', 'wp-media', 'wp-server', 'wp-database', 'wp-constants', 'wp-filesystem' ) as $id ) {
			$this->assertContains( $id, $ids );
		}

		$this->assertSame( get_bloginfo( 'version' ), $this->section( $result, 'wp-core' )['version'] );
		$this->assertSame( 'writable', $this->section( $result, 'wp-filesystem' )['wp-content'] );
		$this->assertStringContainsString( PHP_VERSION, $this->section( $result, 'wp-server' )['php_version'] );
		$this->assertFalse( $result['value']->plugin_failed );
		$this->assertFalse( $result['value']->truncated );
		$this->assertGreaterThanOrEqual( 5, $result['value']->fields_left_out, 'The private fields are counted.' );

		$private = array(
			'wp-core'      => array( 'home_url', 'site_url' ),
			'wp-database'  => array( 'database_user', 'database_host', 'database_name', 'database_prefix' ),
			'wp-constants' => array( 'ABSPATH' ),
		);

		foreach ( $private as $id => $names ) {
			$this->assertSame( array(), array_intersect( $names, array_keys( $this->section( $result, $id ) ) ) );
		}

		$this->assertStringNotContainsString( rtrim( ABSPATH, '/' ), stripslashes( $result['json'] ), 'The WordPress folder is not in it.' );
		$this->assertSame( './wp-content/plugins', $this->section( $result, 'wp-paths-sizes' )['plugins_path'] );
		$this->assertStringNotContainsString( $wpdb->prefix, $result['json'] );
	}

	public function test_leaves_out_what_it_cannot_know() {
		$result = $this->run_report();

		$this->assertArrayNotHasKey( 'dotorg_communication', $this->section( $result, 'wp-core' ), 'The site was not allowed to ask.' );
		$this->assertStringNotContainsString( 'loading...', $result['json'], 'WordPress measures folders in a later request.' );
		$this->assertArrayHasKey( 'post_max_size', $this->section( $result, 'wp-media' ), 'Other sizes stay.' );
	}

	public function test_no_request_leaves_the_site() {
		$sent = array();

		add_filter(
			'pre_http_request',
			static function ( $answer, $args, $url ) use ( &$sent ) {
				$sent[] = $url;

				return $answer;
			},
			1,
			3
		);
		add_action(
			'http_api_debug',
			static function ( $response, $context, $transport, $args, $url ) use ( &$sent ) {
				$sent[] = 'really: ' . $url;
			},
			10,
			5
		);

		$answers = array();
		add_filter(
			'debug_information',
			static function ( $info ) use ( &$answers ) {
				$answers[] = wp_remote_get( 'https://wordpress.org' );
				$answers[] = wp_remote_get( 'https://tl-vendor.test/' );

				return $info;
			}
		);

		$this->assertTrue( $this->run_report()['ok'] );
		$this->assertSame( array( 'https://wordpress.org', 'https://wordpress.org', 'https://tl-vendor.test/' ), $sent );
		$this->assertSame( array( 'trustedlogin_agent_no_http', 'trustedlogin_agent_no_http' ), array( $answers[0]->get_error_code(), $answers[1]->get_error_code() ), 'Only WordPress\'s own question gets an answer.' );
	}

	public function test_wordpress_does_not_look_up_the_address_of_wordpress_org() {
		$texts = array();

		add_filter(
			'gettext',
			static function ( $translation, $text ) use ( &$texts ) {
				$texts[] = $text;

				return $translation;
			},
			10,
			2
		);

		$this->assertTrue( $this->run_report()['ok'] );
		$this->assertContains( 'WordPress.org is reachable', $texts );
		$this->assertNotContains( 'Unable to reach WordPress.org at %1$s: %2$s', $texts, 'WordPress looks it up for this sentence.' );
	}

	public function test_plugins_add_their_sections() {
		$this->add_section(
			array(
				'mode'    => 'live',
				'debug'   => array(
					'label' => 'Debug',
					'value' => 'Ja',
					'debug' => true,
				),
				'limits'  => array(
					'label' => 'Limits',
					'value' => array(
						'rows' => 50,
						'cols' => 0,
					),
				),
				'empty'   => '',
				'markup'  => "<b>Two</b>\nlines <script>alert(1)</script>",
				'nothing' => array(
					'label'   => 'Hidden',
					'value'   => 'HIDDEN-FIELD',
					'private' => true,
				),
				7         => array(
					'label' => 'Numbered',
					'value' => 'seven',
				),
			)
		);

		$result = $this->run_report();

		$this->assertSame(
			array(
				'mode'        => 'live',
				'debug'       => 'true',
				'limits.rows' => '50',
				'limits.cols' => '0',
				'empty'       => 'undefined',
				'markup'      => 'Two lines',
				'Numbered'    => 'seven',
			),
			$this->section( $result, 'acme' )
		);
		$this->assertStringNotContainsString( 'HIDDEN-FIELD', $result['json'] );
	}

	public function test_a_private_section_is_left_out() {
		$before = $this->run_report()['value']->fields_left_out;
		$this->add_section( array( 'a' => 'HIDDEN-ONE', 'b' => 'HIDDEN-TWO' ), array( 'private' => true ) );
		$result = $this->run_report();

		$this->assertNull( $this->section( $result, 'acme' ) );
		$this->assertStringNotContainsString( 'HIDDEN', $result['json'] );
		$this->assertSame( $before + 2, $result['value']->fields_left_out );
	}

	public function test_secrets_that_a_plugin_did_not_mark_are_removed() {
		$this->add_section(
			array(
				'api_key'           => 'plain-words-as-key',
				'conn'              => array(
					'label' => 'Access Token',
					'value' => 'tokenvalue',
				),
				'license'           => 'ABCD-EFGH-1234',
				'webhook'           => 'https://hooks.example/T0/B0/abcdef',
				'stripe'            => 'sk_live_' . '4eC39HqLyjWDarjtT1zdp7dc', // Made up, and split so that secret scanners leave it alone.
				'hash'              => '0123456789abcdef0123456789abcdef',
				'owner'             => 'Jane <jane@customer.example>',
				'server'            => '203.0.113.77',
				'path'              => ABSPATH . 'wp-content/acme.log',
				'elsewhere'         => '/srv/janedoe/private/acme/data.txt',
				'json'              => '{"password":"in-json","mode":"live"}',
				'last_query'        => "SELECT * FROM wp_users WHERE user_login = 'janedoe'",
				'jane@name.example' => 'a name can hold personal data too',
			)
		);

		$result = $this->run_report();
		$fields = $this->section( $result, 'acme' );

		foreach ( array( 'api_key', 'conn', 'license', 'webhook', 'stripe', 'hash' ) as $name ) {
			$this->assertSame( '[redacted]', $fields[ $name ], $name );
		}

		foreach ( array( 'plain-words', 'tokenvalue', 'EFGH', 'hooks.example', 'sk_live', '0123456789abcdef', 'jane@', '203.0.113', 'janedoe', 'in-json' ) as $value ) {
			$this->assertStringNotContainsString( $value, $result['json'] );
		}

		$this->assertSame( './wp-content/acme.log', $fields['path'] );
		$this->assertStringContainsString( 'live', $fields['json'], 'The rest of the value stays.' );
	}

	public function test_the_secrets_of_the_site_are_removed_also_from_the_part_of_wordpress() {
		$salt = 'Acme salt with spaces 1234567890';

		update_option( 'auth_salt', $salt );
		$this->add_section( array( 'note' => "before {$salt} after" ) );
		add_filter(
			'pre_option_permalink_structure',
			static function () use ( $salt ) {
				return "/of-wordpress/{$salt}/";
			}
		);

		$result = $this->run_report();

		$this->assertSame( 'before [secret] after', $this->section( $result, 'acme' )['note'] );
		$this->assertStringNotContainsString( $salt, $result['json'] );
		$this->assertSame( '[path]/of-wordpress/[secret]', $this->section( $result, 'wp-core' )['permalink'] );
	}

	public function test_what_support_needs_stays() {
		$this->add_section(
			array(
				'api_key_set'    => 'Yes',
				'token'          => 'Not set',
				'session'        => false,
				'cache_keys'     => 12,
				'author'         => 'Acme Team',
				'plugin_version' => '5.8.1.2',
				'database'       => array(
					'label' => 'Database version',
					'value' => 'v10.11.6.1-beta2',
				),
			)
		);

		$this->assertSame(
			array(
				'api_key_set'    => 'Yes',
				'token'          => 'Not set',
				'session'        => 'false',
				'cache_keys'     => '12',
				'author'         => 'Acme Team',
				'plugin_version' => '5.8.1.2',
				'database'       => 'v10.11.6.1-beta2',
			),
			$this->section( $this->run_report(), 'acme' )
		);
	}

	public function test_a_version_with_four_parts_and_the_author_stay_in_the_list_of_plugins() {
		$folder = WP_PLUGIN_DIR . '/acme-' . strtolower( wp_generate_password( 12, false ) );

		mkdir( $folder );
		file_put_contents( $folder . '/acme.php', "<?php\n/**\n * Plugin Name: Acme Health\n * Version: 5.8.1.2\n * Author: Acme Team\n */\n" );
		wp_cache_delete( 'plugins', 'plugins' );

		try {
			$plugins = $this->section( $this->run_report(), 'wp-plugins-inactive' );
		} finally {
			unlink( $folder . '/acme.php' );
			rmdir( $folder );
			wp_cache_delete( 'plugins', 'plugins' );
		}

		$this->assertStringContainsString( 'version: 5.8.1.2, author: Acme Team', $plugins['Acme Health'] );
	}

	public function test_a_field_of_wordpress_that_a_plugin_changed_is_cleaned_like_the_plugins_own() {
		add_filter(
			'debug_information',
			static function ( $info ) {
				$info['wp-core']['fields']['version']['value'] = 'jane@customer.example';
				$info['wp-core']['fields']['extra_secret']     = array(
					'label' => 'x',
					'value' => 'LEAK',
				);

				unset( $info['wp-core']['fields']['version']['debug'] );

				return $info;
			}
		);

		$core = $this->section( $this->run_report(), 'wp-core' );

		$this->assertSame( '[email]', $core['version'] );
		$this->assertSame( '[redacted]', $core['extra_secret'] );
	}

	public function test_a_label_of_wordpress_that_a_plugin_changed_is_cleaned_like_the_plugins_own() {
		add_filter(
			'debug_information',
			static function ( $info ) {
				$info['wp-server']['label'] = 'Server of jane@customer.example';
				return $info;
			}
		);

		$this->assertStringNotContainsString( 'jane@', (string) wp_json_encode( $this->run_report() ) );
	}

	public function test_a_plugin_can_not_show_what_wordpress_marked_as_private() {
		add_filter(
			'debug_information',
			static function ( $info ) {
				unset( $info['wp-database']['fields']['database_user']['private'] );
				$info['wp-database']['fields']['database_host']['private'] = false;

				return $info;
			}
		);

		$database = $this->section( $this->run_report(), 'wp-database' );

		$this->assertArrayHasKey( 'server_version', $database );
		$this->assertArrayNotHasKey( 'database_user', $database );
		$this->assertArrayNotHasKey( 'database_host', $database );
	}

	public function texts_of_plugins() {
		return array(
			'a text'       => array(
				static function () {
					return 'TEXT-OF-THE-PLUGIN';
				},
			),
			'an exception' => array(
				static function () {
					throw new RuntimeException( 'MESSAGE-OF-THE-PLUGIN' );
				},
			),
		);
	}

	/**
	 * @dataProvider texts_of_plugins
	 *
	 * @param callable $plugin Function on the filters.
	 */
	public function test_a_plugin_has_no_part_in_what_wordpress_says_of_updates( $plugin ) {
		add_filter( 'plugin_auto_update_debug_string', $plugin );
		add_filter( 'theme_auto_update_debug_string', $plugin );
		add_filter( 'plugins_auto_update_enabled', '__return_true' );
		add_filter( 'themes_auto_update_enabled', '__return_true' );

		$result = $this->run_report();

		$this->assertNotEmpty( $this->section( $result, 'wp-active-theme' ) );
		$this->assertStringNotContainsString( 'OF-THE-PLUGIN', $result['json'] );
		$this->assertSame( 10, has_filter( 'plugin_auto_update_debug_string', $plugin ), 'The plugin is still on the filter.' );
	}

	public function test_a_name_in_another_language_hides_its_value() {
		$this->add_section(
			array(
				'smtp_pw'  => 'LEAK',
				'kennwort' => 'LEAK',
				'license'  => 'LEAK',
				'labeled'  => array(
					'label' => 'Kennwort',
					'value' => 'LEAK',
				),
			)
		);

		$this->assertSame( array( '[redacted]' ), array_values( array_unique( $this->section( $this->run_report(), 'acme' ) ) ) );
	}

	/**
	 * What a plugin can do instead of adding its section.
	 *
	 * @return array
	 */
	public function plugins_that_fail() {
		return array(
			'an exception' => array(
				static function () {
					throw new RuntimeException( 'MESSAGE-OF-THE-PLUGIN' );
				},
			),
			'an error'     => array(
				static function ( $info ) {
					return $info->missing();
				},
			),
			'no report'    => array( '__return_null' ),
		);
	}

	/**
	 * @dataProvider plugins_that_fail
	 *
	 * @param callable $plugin Function on the filter.
	 */
	public function test_a_plugin_that_fails_does_not_cost_the_part_of_wordpress( $plugin ) {
		add_filter( 'debug_information', $plugin );

		$result = $this->run_report();

		$this->assertTrue( $result['value']->plugin_failed );
		$this->assertSame( get_bloginfo( 'version' ), $this->section( $result, 'wp-core' )['version'] );
		$this->assertStringNotContainsString( 'MESSAGE-OF-THE-PLUGIN', $result['json'] );
		$this->assertSame( 10, has_filter( 'debug_information', $plugin ), 'The plugin is still on the filter.' );
	}

	public function test_a_write_of_a_plugin_is_not_carried_out_and_the_report_stays() {
		update_option( 'acme_seen', 'before' );

		add_filter(
			'debug_information',
			static function ( $info ) {
				global $wpdb;

				$stored = array(
					update_option( 'acme_seen', 'after' ),
					update_option( 'acme_new', 'new' ),
					$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'acme_seen'" ),
				);

				$info['acme'] = array(
					'label'  => 'Acme',
					'fields' => array(
						'stored' => array(
							'label' => 'Stored',
							'value' => wp_json_encode( $stored ),
						),
						'read'   => array(
							'label' => 'Read',
							'value' => $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'acme_seen'" ),
						),
					),
				);

				return $info;
			}
		);

		$acme = $this->section( $this->run_report(), 'acme' );

		$this->assertSame( '[false,false,false]', $acme['stored'], 'The plugin learns that nothing was stored.' );
		$this->assertSame( 'before', $acme['read'] );
		wp_cache_flush();
		$this->assertSame( 'before', get_option( 'acme_seen' ) );
		$this->assertFalse( get_option( 'acme_new' ) );

		$this->assertTrue( update_option( 'acme_seen', 'later' ), 'Afterwards the site can write again.' );
	}

	public function test_a_large_report_is_cut_and_not_withheld() {
		$fields = array();

		for ( $i = 0; $i < 400; $i++ ) {
			$fields[ "field_{$i}" ] = str_repeat( "Some words {$i} ", 60 );
		}

		$this->add_section( $fields );
		$result = $this->run_report();
		$acme   = $this->section( $result, 'acme' );

		$this->assertTrue( $result['value']->truncated );
		$this->assertLessThanOrEqual( SiteHealth::OUTPUT_LIMIT, strlen( wp_json_encode( $result['value'] ) ) );
		$this->assertGreaterThan( 100, count( $acme ) );
		$this->assertLessThan( 400, count( $acme ) );
		$this->assertNotNull( $this->section( $result, 'wp-filesystem' ), 'The part of WordPress comes first.' );
	}

	public function test_stops_cleaning_when_the_time_is_up() {
		$report = SiteHealth::read( 0 );

		$this->assertTrue( $report['truncated'] );
		$this->assertSame( array(), $report['sections'] );
	}

	public function test_the_cleaner_shortens_a_long_value_and_keeps_its_markers_apart() {
		$cleaner = new LogCleaner( '/srv/site/', '/srv/site/wp-content', array( 'S3cret-Value' ), array( 'shop_db' ) );

		$this->assertSame( LogCleaner::LINE_LIMIT, mb_strlen( $cleaner->value( str_repeat( 'word ', 1000 ), false ) ) );
		$this->assertStringEndsWith( LogCleaner::CUT, $cleaner->value( str_repeat( 'word ', 1000 ), true ) );
		$this->assertSame( 'a  b', $cleaner->value( "a\x01\x10\x02 b", false ), 'Nobody can write a marker.' );

		foreach ( array( true, false ) as $is_from_wordpress ) {
			$this->assertSame( './a.php and [secret] in [secret]', $cleaner->value( '/srv/site/a.php and S3cret-Value in shop_db', $is_from_wordpress ) );
		}
	}
}
