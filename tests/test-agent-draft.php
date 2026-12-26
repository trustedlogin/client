<?php
/**
 * The draft of `agent/can_read` that a vendor's developer starts from.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Agent\Draft;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * @group agent
 */
class TrustedLoginAgentDraftTest extends AgentTestCase {

	/**
	 * Folder of the plugin.
	 *
	 * @var string
	 */
	private $folder;

	public function setUp(): void {
		parent::setUp();

		$this->folder = wp_normalize_path( realpath( sys_get_temp_dir() ) ) . '/tl-agent-draft-' . strtolower( wp_generate_password( 12, false ) );

		register_post_type( 'acme_form', array( 'label' => 'Forms' ) );
		register_post_type( 'acme_empty', array( 'label' => 'Empty' ) );
		register_post_type( 'order_form', array( 'label' => 'Order Forms' ) );
		register_post_type( 'not_ours', array( 'label' => 'Not ours' ) );
	}

	public function tearDown(): void {
		global $wpdb;

		foreach ( array( 'acme_form', 'acme_empty', 'order_form', 'not_ours' ) as $type ) {
			foreach ( get_posts( array( 'post_type' => $type, 'post_status' => 'any', 'numberposts' => -1 ) ) as $post ) {
				wp_delete_post( $post->ID, true );
			}

			unregister_post_type( $type );
		}

		$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}acme_log, {$wpdb->prefix}ac_entry, {$wpdb->prefix}not_ours" );

		foreach ( array( '/vendor/lib.php', '/main.php', '/readme.txt' ) as $file ) {
			is_file( $this->folder . $file ) && unlink( $this->folder . $file );
		}

		foreach ( array( '/vendor', '' ) as $folder ) {
			is_dir( $this->folder . $folder ) && rmdir( $this->folder . $folder );
		}

		parent::tearDown();
	}

	private function use_code( $code, $of_others = '' ) {
		wp_mkdir_p( $this->folder . '/vendor' );
		file_put_contents( $this->folder . '/main.php', '<?php ' . $code );
		file_put_contents( $this->folder . '/vendor/lib.php', '<?php ' . $of_others );
		file_put_contents( $this->folder . '/readme.txt', "do_action( 'text_a' ); do_action( 'text_b' ); do_action( 'text_c' );" );
	}

	/**
	 * The draft as a developer pastes it into the `agent` settings.
	 *
	 * @param string $draft Draft.
	 *
	 * @return array
	 */
	private function settings( $draft ) {
		return eval( "return array(\n{$draft});" );
	}

	private function add_post( $type, array $meta, $content = '' ) {
		$id = wp_insert_post( wp_slash( array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => 'NOT-SHOWN', 'post_content' => $content ) ) );

		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, wp_slash( $value ) );
		}
	}

	public function test_a_draft_holds_the_names_of_the_plugin_and_no_values() {
		global $wpdb;

		$this->use_code(
			"do_action( 'acme_save', 1 ); apply_filters( 'acme_total', 2 ); apply_filters_ref_array( 'acme/view', array() ); do_action( 'other_hook' ); register_post_type( 'order_form', array() ); update_option( 'forms_theme', 1 ); register_setting( 'acme', 'forms_mode' ); update_option( 'blogname', 1 ); update_post_meta( 5, 'itemCount', 1 ); save_field( 'theme_name' ); get_post_meta( \$id, \"order_note\", true ); \$wpdb->get_var( \"SELECT 1 FROM {\$wpdb->prefix}posts\" ); \$wpdb->query( \"SELECT 1 FROM {\$wpdb->prefix}ac_entry\" );",
			str_repeat( "do_action( 'library_hook' );", 20 ) . "register_post_type( 'not_ours', array() );"
		);
		$this->add_post(
			'acme_form',
			array(
				'_acme_default_layout' => array( 'rows' => 'NOT-SHOWN' ),
				'_acme_api_key'        => 'NOT-SHOWN',
				'_acme_billing_city'   => 'NOT-SHOWN',
				'_edit_lock'           => 'NOT-SHOWN',
				'itemCount'            => 'NOT-SHOWN',
				'_yoast_title'         => 'NOT-SHOWN',
				'_theme_name'          => 'NOT-SHOWN',
				'jane@customer.example' => 'NOT-SHOWN',
			),
			'{"rules":["NOT-SHOWN"],"smtpPassword":"NOT-SHOWN"}'
		);
		$this->add_post( 'acme_form', array( '_acme_default_layout' => array( 'columns' => 'NOT-SHOWN' ) ) );
		$this->add_post( 'order_form', array( 'order_note' => 'NOT-SHOWN' ), 'NOT-SHOWN' );
		$this->add_post( 'not_ours', array( 'field' => 'NOT-SHOWN' ) );

		update_option(
			'acme_options',
			array(
				'cache_time'  => 'NOT-SHOWN',
				'currency'    => 'NOT-SHOWN',
				'license_key' => 'NOT-SHOWN',
				'fromEmail'   => 'NOT-SHOWN',
				5             => 'NOT-SHOWN',
				'1.2.3'       => 'NOT-SHOWN',
				'jane@customer.example' => 'NOT-SHOWN',
				'Jane Doe'    => 'NOT-SHOWN',
			)
		);
		update_option( 'acme_access', array( 'token' => 'NOT-SHOWN' ) );
		update_option( 'acme_order', array( 'NOT-SHOWN' ) );
		update_option( 'acme_db_version', 'NOT-SHOWN' );
		update_option( 'acmes_other', 'NOT-SHOWN' );
		update_option( 'forms_theme', 'NOT-SHOWN' );
		update_option( 'forms_mode', 'NOT-SHOWN' );
		update_option( 'other_option', 'NOT-SHOWN' );

		foreach ( array( 'acme_log', 'ac_entry', 'not_ours' ) as $table ) {
			$wpdb->query( "CREATE TABLE {$wpdb->prefix}{$table} ( id int ) ENGINE=InnoDB" );
		}

		$draft = ( new Draft( $this->folder ) )->text();

		$this->assertStringNotContainsString( 'NOT-SHOWN', $draft );
		$this->assertSame(
			array(
				'form'        => array(
					'post_type' => 'acme_form',
					'fields'    => array(
						'_acme_default_layout' => array(
							'columns' => 'Columns',
							'rows'    => 'Rows',
						),
						'post_content'         => array( 'rules' => 'Rules' ),
						'itemCount'            => 'Item count',
						'_theme_name'          => 'Theme name',
					),
				),
				'order-form'  => array(
					'post_type' => 'order_form',
					'fields'    => array( 'order_note' => 'Order note' ),
				),
				'settings'    => array(
					'options' => array(
						'acme_options' => array( 'currency' => 'Currency' ),
						'acme_order'   => 'Order',
						'forms_mode'   => 'Forms mode',
						'forms_theme'  => 'Forms theme',
					),
				),
				'custom-code' => array( 'prefix' => 'acme' ),
			),
			$this->settings( $draft )['can_read']
		);

		foreach ( array( "post type acme_empty here", "{$wpdb->prefix}ac_entry, {$wpdb->prefix}acme_log.", 'post_content.smtpPassword, _acme_api_key, acme_access.token, acme_options.license_key.', 'the customers of the site: _acme_billing_city, acme_options.fromEmail.', 'of other plugins: _yoast_title.', '3 with a name that can be a value' ) as $note ) {
			$this->assertStringContainsString( $note, $draft );
		}

		$this->assertDoesNotMatchRegularExpression( '/customer\.example|Jane Doe/', $draft, 'A name that is a value.' );

		// The SDK takes it as it is.
		$client = AgentSite::start( $this->settings( $draft ) );

		$this->assertSame( array(), $client->agent()->registry()->errors() );
		$this->assertSame( 'Read Forms', $client->agent()->registry()->get( 'form' )['label'] );
	}

	public function hooks() {
		return array(
			'one word'                       => array( array( 'acme_a', 'acme/b', 'acme.c', 'other_a' ), array( 'prefix' => 'acme' ) ),
			'two words'                      => array( array( 'code_snippets_a', 'code_snippets/b', 'code_snippets_c' ), array( 'prefix' => 'code_snippets' ) ),
			'two words in some'              => array( array( 'acme_form_a', 'acme_form_b', 'acme_c_d', 'acme_e' ), array( 'prefix' => 'acme' ) ),
			'a second one that starts alike' => array( array( 'edd_a', 'edd_b', 'edds_c' ), array( 'prefix' => array( 'edd', 'edds' ) ) ),
			'a second one that is rare'      => array( array_merge( array_fill( 0, 200, 'edd_a' ), array( 'edds_c' ) ), array( 'prefix' => 'edd' ) ),
			'a short one'                    => array( array( 'gv_a', 'gv_b', 'gvs_c' ), null ),
			'a word of WordPress'            => array( array( 'admin_a', 'admin_b' ), null ),
		);
	}

	/**
	 * @dataProvider hooks
	 */
	public function test_finds_how_the_names_of_hooks_start( array $hooks, $expected ) {
		$this->use_code( "do_action( '" . implode( "' ); do_action( '", $hooks ) . "' );" );

		$text  = ( new Draft( $this->folder ) )->text();
		$draft = $this->settings( $text )['can_read'];

		$this->assertSame( $expected, $draft['custom-code'] ?? null );
		$this->assertSame( null === $expected, false !== strpos( $text, 'too short or too common' ) );

		// The SDK takes it as it is.
		$this->assertSame( array(), AgentSite::start( $this->settings( $text ) )->agent()->registry()->errors() );
	}

	public function test_there_is_no_draft_without_hooks() {
		$this->use_code( 'echo 1;' );

		$this->assertSame( '', ( new Draft( $this->folder ) )->text() );
	}

	public function personal_names() {
		$names = array(
			true  => 'email user_email fromEmail billing_first_name _shipping_city first_name last_name lastName phone telephone mobile_number address address_1 ip user_ip ip_address customer_id payer_name date_of_birth birthday user_agent postcode zip iban vat_number recipient',
			false => 'layout rules columns name form_name email_template email_enabled shipping_method_ids street_view_mode zip_files script description equip tooltip phonetic addressable',
		);
		$out   = array();

		foreach ( $names as $is_personal => $list ) {
			foreach ( explode( ' ', $list ) as $name ) {
				$out[ $name ] = array( $name, (bool) $is_personal );
			}
		}

		return $out;
	}

	/**
	 * @dataProvider personal_names
	 */
	public function test_names_of_personal_data_are_left_out( $name, $is_personal ) {
		$this->use_code( "do_action( 'acme_save' );" );
		update_option( 'acme_options', array( $name => 1, 'other' => 1 ) );

		$draft = ( new Draft( $this->folder ) )->text();

		$this->assertSame( $is_personal, ! isset( $this->settings( $draft )['can_read']['settings']['options']['acme_options'][ $name ] ) );
		$this->assertSame( $is_personal, false !== strpos( $draft, "acme_options.{$name}." ), 'The comment names it.' );
	}

	public function test_a_name_can_not_leave_the_comment_or_the_text() {
		$this->use_code( "do_action( 'acme_save' );" );
		update_option( 'acme_options', array( "token\nphpinfo();//?><b>" => 1, "a'\\" => 1, 'plain' => 1 ) );

		$draft = ( new Draft( $this->folder ) )->text();

		$this->assertStringNotContainsString( 'phpinfo', $draft );
		$this->assertSame( array( 'plain' => 'Plain' ), $this->settings( $draft )['can_read']['settings']['options']['acme_options'] );
	}
}
