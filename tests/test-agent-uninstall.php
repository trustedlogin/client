<?php
/**
 * Client::uninstall() removes agent access and what it stored.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Client;
use TrustedLogin\Cron;
use TrustedLogin\Tests\Helpers\AgentProcess;
use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * One plugin of the vendor, or two that share a namespace.
 *
 * @group agent
 */
class TrustedLoginAgentUninstallTest extends AgentTestCase {

	/**
	 * Plugin folders this test added.
	 *
	 * @var string[]
	 */
	private $plugins = array();

	public function tearDown(): void {
		// The copies of another plugin would keep the tables.
		delete_option( $this->agent->storage()->option( 'agent_copies' ) );

		foreach ( $this->plugins as $folder ) {
			if ( is_link( $folder ) ) {
				unlink( $folder );
			}
		}

		parent::tearDown();
	}

	/**
	 * Folder of a plugin. Two test runs can share one WordPress.
	 *
	 * @param string $name Plugin.
	 *
	 * @return string
	 */
	private function folder( $name ) {
		return $name . '-' . getmypid();
	}

	/**
	 * Installs a plugin that brings this copy of the SDK.
	 *
	 * @param string $name Plugin.
	 *
	 * @return string File that the agent tables remember the copy by.
	 */
	private function install_plugin( $name ) {
		$folder = WP_PLUGIN_DIR . '/' . $this->folder( $name );

		if ( ! is_dir( WP_PLUGIN_DIR ) ) {
			mkdir( WP_PLUGIN_DIR, 0777, true );
		}

		symlink( dirname( __DIR__ ), $folder );
		$this->plugins[] = $folder;

		return $this->folder( $name ) . '/src/Agent/Storage.php';
	}

	/**
	 * Deletes one of the vendor's plugins, as WordPress does.
	 *
	 * @param string $plugin    Plugin that is deleted.
	 * @param string $runs_from Plugin that the SDK was loaded from.
	 *
	 * @return array Report.
	 */
	private function delete_plugin( $plugin, $runs_from ) {
		$process = new AgentProcess( 'uninstall' );
		$process->give(
			array(
				'plugin'    => $this->folder( $plugin ) . '/plugin.php',
				'runs_from' => $this->folder( $runs_from ),
			)
		);
		$report = $process->answer();
		wp_cache_flush();

		return $report;
	}

	/**
	 * The namespace's agent tables on the current site.
	 *
	 * @return string[]
	 */
	private function tables() {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( substr( $this->agent->storage()->table( 'grants' ), 0, -strlen( 'grants' ) ) ) . '%' ) );
	}

	/**
	 * The namespace's agent options on the current site.
	 *
	 * @return string[]
	 */
	private function options() {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( $this->agent->storage()->option( '' ) ) . '%' ) );
	}

	/**
	 * Sends a call for the grant made with support access.
	 *
	 * @param array $grant Grant.
	 *
	 * @return array HTTP status and code.
	 */
	private function code_of_call( array $grant ) {
		$actor  = array(
			'id'   => 'bot-1',
			'run'  => 'first-run',
			'type' => 'bot',
		);
		$answer = $this->call( $grant, 'tl-environment', array(), array( 'actor' => $actor ) );

		return array( $answer[0], isset( $answer[1]['code'] ) ? $answer[1]['code'] : 'ok' );
	}

	public function test_uninstall_removes_the_agent_tables_and_options() {
		$grant = $this->grant_with_agent();
		$this->assertSame( array( 200, 'ok' ), $this->code_of_call( $grant ) );
		$this->agent->cron();

		$report = Client::uninstall( AgentSite::NS );

		$this->assertSame( 4, $report['agent_tables'] );
		$this->assertSame( array(), $this->tables() );
		$this->assertSame( array(), $this->options() );
		$this->assertSame( array( 503, 'not_configured' ), $this->code_of_call( $grant ) );

		// The plugin is installed again, and the customer grants agent access again.
		$this->client = AgentSite::start();
		$this->assertNotSame( $grant['id'], $this->grant_with_agent()['id'] );
		$this->assertSame( array( 401, 'unauthorized' ), $this->code_of_call( $grant ) );
	}

	public function test_the_uninstall_code_of_the_guide_leaves_nothing_at_the_service() {
		$guide = file_get_contents( dirname( __DIR__ ) . '/docs/agent-access.md' );

		$this->assertSame( 1, preg_match( '/```php\n([^`]*Client::uninstall\([^`]*)```/', $guide, $match ) );

		$this->grant_with_agent();
		$this->assertCount( 1, AgentSite::read_list( AgentSite::ENVELOPES ) );

		$settings = AgentSite::settings();
		eval( str_replace( '\ProBlockBuilder\\', '\\', $match[1] ) );

		$this->assertSame( array(), AgentSite::read_list( AgentSite::ENVELOPES ), 'The vendor cannot start a run.' );
		$this->assertFalse( $this->agent->storage()->installed() );
	}

	public function test_uninstall_reports_no_tables_on_a_site_without_agent_access() {
		$this->agent->uninstall();

		$this->assertSame( 0, Client::uninstall( AgentSite::NS )['agent_tables'] );
	}

	public function test_agent_access_ends_before_the_service_is_asked() {
		$grant  = $this->grant_with_agent();
		$codes  = array();
		$listen = function ( $answer, $args ) use ( &$codes, $grant ) {
			if ( 'DELETE' === $args['method'] ) {
				$codes[] = $this->code_of_call( $grant );
			}

			return $answer;
		};

		$this->assertSame( array( 200, 'ok' ), $this->code_of_call( $grant ) );

		add_filter( 'pre_http_request', $listen, 10, 2 );
		Client::uninstall( AgentSite::config() );
		remove_filter( 'pre_http_request', $listen, 10 );

		$this->assertSame( array( array( 503, 'not_configured' ) ), $codes );
	}

	public function test_uninstall_removes_agent_access_from_every_site_first() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'A network has more than one site.' );
		}

		$this->grant_with_agent();
		$other = $this->new_site();

		switch_to_blog( $other );
		$this->publish_keys( $this->key );
		$this->collect_deliveries();
		$grant = $this->grant_from_link();
		$this->assertIsArray( $grant );
		$this->assertCount( 4, $this->tables() );
		restore_current_blog();

		$left   = array();
		$listen = function ( $answer, $args ) use ( &$left, $other ) {
			if ( 'DELETE' === $args['method'] ) {
				switch_to_blog( $other );
				$left = array_merge( $left, $this->tables() );
				restore_current_blog();
			}

			return $answer;
		};

		add_filter( 'pre_http_request', $listen, 10, 2 );
		$report = Client::uninstall( AgentSite::config() );
		remove_filter( 'pre_http_request', $listen, 10 );

		$this->assertSame( 8, $report['agent_tables'] );
		$this->assertSame( 1, $report['saas_revokes'] );
		$this->assertSame( array(), $left, 'The other site is done before the first request.' );
		$this->assertSame( array(), $this->tables() );
		$this->assertSame( get_main_site_id(), get_current_blog_id() );

		switch_to_blog( $other );
		$this->assertSame( array(), $this->tables() );
		$this->assertSame( array(), $this->options() );
		restore_current_blog();
	}

	public function test_uninstall_of_one_plugin_keeps_the_log_of_the_other() {
		$free = $this->install_plugin( 'acme-free' );
		$pro  = $this->install_plugin( 'acme-pro' );
		$grant = $this->grant_with_agent();
		$this->remember( array( $free, $pro ) );

		$report = $this->delete_plugin( 'acme-free', 'acme-free' );

		$this->assertSame( 0, $report['agent_tables'] );
		$this->assertCount( 4, $this->tables() );
		$this->assertSame( array( $pro ), $this->agent_copies() );
		$this->assertSame( 'support access ended', $this->grant_row( $grant['id'] )['end_reason'] );
		$this->assertSame( array( 409, 'ended' ), $this->code_of_call( $grant ) );

		// The other plugin tells the customer.
		do_action( Cron::RECONCILE_HOOK );
		$this->assertCount( 1, $this->mails );
		$this->remember( array( $pro ) );

		$this->assertSame( 4, $this->delete_plugin( 'acme-pro', 'acme-pro' )['agent_tables'] );
		$this->assertSame( array(), $this->tables() );
	}

	public function test_uninstall_keeps_the_log_when_the_sdk_runs_from_the_other_plugin() {
		$free = $this->install_plugin( 'acme-free' );
		$pro  = $this->install_plugin( 'acme-pro' );
		update_option( 'active_plugins', array( $this->folder( 'acme-pro' ) . '/plugin.php' ) );
		$this->grant_with_agent();
		$from_a_link = $this->mint();
		$this->remember( array( $free ) );

		// Both plugins use the same PHP prefix, so PHP has the classes of the active one.
		$this->assertSame( 0, $this->delete_plugin( 'acme-free', 'acme-pro' )['agent_tables'] );
		$this->assertSame( array( $pro ), $this->agent_copies() );
		$this->assertCount( 4, $this->tables() );
		$this->assertSame( 'support access ended', $this->grant_row( $from_a_link['id'] )['end_reason'], 'Access without a support user ends too.' );
	}

	public function test_uninstall_of_two_plugins_at_once_removes_the_tables() {
		$free = $this->install_plugin( 'acme-free' );
		$pro  = $this->install_plugin( 'acme-pro' );
		$this->grant_with_agent();
		$this->remember( array( $free, $pro ) );

		$this->assertSame( 0, $this->delete_plugin( 'acme-free', 'acme-free' )['agent_tables'] );
		unlink( WP_PLUGIN_DIR . '/' . $this->folder( 'acme-free' ) );

		// WordPress defines WP_UNINSTALL_PLUGIN once in a request, with the first plugin.
		$this->assertSame( 4, $this->delete_plugin( 'acme-free', 'acme-pro' )['agent_tables'] );
	}

	public function test_a_plugin_that_was_deleted_without_uninstall_does_not_keep_the_tables() {
		$free = $this->install_plugin( 'acme-free' );
		$this->grant_with_agent();
		$this->remember( array( $free, 'acme-gone/src/Agent/Storage.php' ) );

		$this->assertSame( 4, $this->delete_plugin( 'acme-free', 'acme-free' )['agent_tables'] );
	}

	public function test_the_hourly_job_remembers_each_copy_once() {
		$this->agent->cron();
		$this->agent->cron();

		$file    = dirname( __DIR__ ) . '/src/Agent/Storage.php';
		$plugins = WP_PLUGIN_DIR . '/';
		// A copy in the plugins folder is remembered from there on, so a moved site still finds it.
		$copy = 0 === strpos( $file, $plugins ) ? substr( $file, strlen( $plugins ) ) : $file;

		$this->assertSame( array( $copy ), $this->agent_copies() );
	}

	public function test_removing_only_agent_data_keeps_the_log_of_another_plugin_too() {
		$pro   = $this->install_plugin( 'acme-pro' );
		$grant = $this->grant_with_agent();
		$this->remember( array( $pro ) );

		$this->assertSame( 0, $this->agent->uninstall()['tables'] );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );
	}

	/**
	 * Sets the copies of the SDK that use the tables.
	 *
	 * @param string[] $copies Files.
	 */
	private function remember( array $copies ) {
		update_option( $this->agent->storage()->option( 'agent_copies' ), $copies );
	}

	/**
	 * The copies of the SDK that use the tables.
	 *
	 * @return string[]
	 */
	private function agent_copies() {
		return array_values( (array) get_option( $this->agent->storage()->option( 'agent_copies' ) ) );
	}
}
