<?php
/**
 * Base for the tests of agent access.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Tests\Helpers;

use TrustedLogin\Agent\Agent;
use TrustedLogin\Agent\Codec;
use TrustedLogin\Client;
use TrustedLogin\Logging;
use TrustedLogin\SupportUser;
use Yoast\PHPUnitPolyfills\Polyfills\AssertionRenames;

require_once __DIR__ . '/AgentSite.php';
require_once __DIR__ . '/AgentProcess.php';
require_once __DIR__ . '/AgentRedirect.php';
require_once __DIR__ . '/AgentDelivery.php';

/**
 * Runs without the transaction WP_UnitTestCase puts around a test. Agent access needs
 * a connection that commits each statement, WordPress's test library would make its
 * tables temporary, and the processes a test starts read what it wrote. So each test
 * removes its own rows, users and options afterwards.
 */
abstract class AgentTestCase extends \WP_UnitTestCase {

	// WordPress 5.7 runs its tests with PHPUnit 7.
	use AssertionRenames;

	/**
	 * Whether the agent tables exist before each test, as after a site's first agent grant.
	 *
	 * @var bool
	 */
	protected $has_tables = true;

	/**
	 * The vendor's client on this site.
	 *
	 * @var Client
	 */
	protected $client;

	/**
	 * Its agent module.
	 *
	 * @var Agent
	 */
	protected $agent;

	/**
	 * The vendor's signing key, which the vendor site publishes as active.
	 *
	 * @var array
	 */
	protected $key;

	/**
	 * Sites added to the network during the test.
	 *
	 * @var int[]
	 */
	private $new_sites = array();

	/**
	 * Emails sent during the test.
	 *
	 * @var array[]
	 */
	protected $mails = array();

	/**
	 * Rows to put back after the test, by table.
	 *
	 * @var array
	 */
	private $rows_before = array();

	/**
	 * The $_SERVER of before the test.
	 *
	 * @var array
	 */
	private $server_before = array();

	/**
	 * Leaves each statement to be committed on its own.
	 */
	public function start_transaction() {
		global $wpdb;

		$wpdb->query( 'SET autocommit = 1' );
	}

	/**
	 * Quiets the shutdown functions of the route, which run after the agent tables are gone.
	 */
	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();

		register_shutdown_function(
			static function () {
				$GLOBALS['wpdb']->suppress_errors( true );
			}
		);
	}

	public function setUp(): void {
		parent::setUp();

		$this->server_before = $_SERVER;

		foreach ( $this->restored_tables() as $table => $key ) {
			$this->rows_before[ $table ] = $this->rows( $table, $key );
		}

		$this->client = AgentSite::start();
		$this->agent  = AgentSite::agent();
		$this->key    = self::new_key();
		$this->mails  = array();

		$this->publish_keys( $this->key );
		$this->agent->uninstall();

		if ( $this->has_tables ) {
			$this->assertSame( '', $this->agent->storage()->install(), 'The agent tables are ready.' );
			$this->cache_keys( $this->key );
		}

		add_filter(
			'pre_wp_mail',
			function ( $sent, $mail ) {
				$this->mails[] = $mail;

				return true;
			},
			10,
			2
		);

		wp_set_current_user( 1 );
	}

	public function tearDown(): void {
		global $wpdb;

		while ( is_multisite() && ms_is_switched() ) {
			restore_current_blog();
		}

		$this->agent->uninstall();

		foreach ( $this->new_sites as $site_id ) {
			switch_to_blog( $site_id );
			$this->agent->uninstall();
			restore_current_blog();
			wp_delete_site( $site_id );
		}

		foreach ( $this->restored_tables() as $table => $key ) {
			$before = $this->rows_before[ $table ];
			$after  = $this->rows( $table, $key );

			foreach ( array_diff_key( $after, $before ) as $id => $row ) {
				$wpdb->delete( $table, array( $key => $id ) );
			}

			foreach ( $before as $id => $row ) {
				if ( ! isset( $after[ $id ] ) || $after[ $id ] !== $row ) {
					$wpdb->replace( $table, $row );
				}
			}
		}

		wp_cache_flush();

		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		$_SERVER  = $this->server_before;

		$GLOBALS['wp_rest_server'] = null;
		$GLOBALS['wp_roles']       = null;

		// Counts the runs of a cron hook, which the test library resets.
		unset( $GLOBALS['trustedlogin_retry_runs'] );

		parent::tearDown();
	}

	/**
	 * Adds a site to the network.
	 *
	 * @return int Site ID.
	 */
	protected function new_site(): int {
		$site_id           = self::factory()->blog->create();
		$this->new_sites[] = $site_id;

		return $site_id;
	}

	/**
	 * WordPress tables that the tests write to, with their primary keys.
	 *
	 * @return array
	 */
	private function restored_tables(): array {
		global $wpdb;

		$tables = array(
			$wpdb->options  => 'option_id',
			$wpdb->users    => 'ID',
			$wpdb->usermeta => 'umeta_id',
		);

		if ( is_multisite() ) {
			$tables[ $wpdb->sitemeta ] = 'meta_id';
		}

		return $tables;
	}

	/**
	 * All rows of a table.
	 *
	 * @param string $table Table.
	 * @param string $key   Primary key.
	 *
	 * @return array Rows by primary key.
	 */
	private function rows( string $table, string $key ): array {
		global $wpdb;

		return array_column( $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ), null, $key );
	}

	/**
	 * A new Ed25519 signing key.
	 *
	 * @return array{id: string, secret: string, public_key: string}
	 */
	protected static function new_key(): array {
		$pair   = sodium_crypto_sign_keypair();
		$public = sodium_crypto_sign_publickey( $pair );

		return array(
			'id'         => Codec::key_id( $public ),
			'secret'     => sodium_crypto_sign_secretkey( $pair ),
			'public_key' => bin2hex( $public ),
		);
	}

	/**
	 * Sets the signing keys the vendor site answers with.
	 *
	 * @param array      $active  Key with status active.
	 * @param array|null $retired Key with status retired.
	 */
	protected function publish_keys( array $active, ?array $retired = null ) {
		$keys = array( self::listed( $active, 'active' ) );

		if ( $retired ) {
			$keys[] = self::listed( $retired, 'retired' );
		}

		AgentSite::write( AgentSite::KEY_LIST, $keys );
	}

	/**
	 * Puts a key in this site's copy of the vendor's list, as if it was fetched at that time.
	 *
	 * @param array    $key          Key.
	 * @param string   $status       Status.
	 * @param int|null $generated_at When the list was made. Default: now.
	 */
	protected function cache_keys( array $key, string $status = 'active', $generated_at = null ) {
		$this->agent->keys()->store(
			array(
				'generated_at' => null === $generated_at ? time() : $generated_at,
				'keys'         => array( $key['id'] => self::listed( $key, $status ) ),
			)
		);
	}

	/**
	 * A key as the vendor's list shows it.
	 *
	 * @param array  $key    Key.
	 * @param string $status Status.
	 *
	 * @return array
	 */
	private static function listed( array $key, string $status ): array {
		return array(
			'id'         => $key['id'],
			'public_key' => $key['public_key'],
			'status'     => $status,
		);
	}

	/**
	 * Creates a grant for the vendor's key, without a request link or support access.
	 *
	 * @param string[] $operations Operations it allows.
	 * @param array    $changes    Changes to the grant.
	 *
	 * @return array Grant row.
	 */
	protected function mint( array $operations = array( 'tl-environment' ), array $changes = array() ): array {
		$hashes = array();

		foreach ( $operations as $name ) {
			$hashes[ $name ] = $this->agent->registry()->get( $name )['hash'];
		}

		$grant = $this->agent->grants()->mint(
			array_merge(
				array(
					'request_id'         => Codec::random_id(),
					'run_ref'            => Codec::random_id(),
					'reference'          => 'TICKET-1',
					'actor_policy'       => 'bot',
					'operations'         => $hashes,
					'key_id'             => $this->key['id'],
					'key_pub'            => $this->key['public_key'],
					'expires_at'         => time() + HOUR_IN_SECONDS,
					'inactivity_seconds' => HOUR_IN_SECONDS,
					'created_by'         => 1,
				),
				$changes
			)
		);

		$this->assertIsArray( $grant );

		return $grant;
	}

	/**
	 * Signs a call as the Connector does.
	 *
	 * @param array  $grant     Grant: `id` and `run_ref`.
	 * @param string $operation Operation.
	 * @param array  $input     Input.
	 * @param array  $changes   `actor`, `ts`, `audience`, `body` or `sign_with` (another key's secret) to use instead.
	 *
	 * @return array{headers: array, body: string}
	 */
	protected function sign( array $grant, string $operation, array $input = array(), array $changes = array() ): array {
		$body  = isset( $changes['body'] ) ? $changes['body'] : (string) wp_json_encode(
			array(
				'operation' => $operation,
				'input'     => (object) $input,
			),
			JSON_UNESCAPED_SLASHES
		);
		$actor = isset( $changes['actor'] ) ? $changes['actor'] : array(
			'connector_user' => 12,
			'id'             => 'bot-1',
			'run'            => $grant['run_ref'],
			'type'           => 'bot',
		);
		$actor = Codec::b64url_encode( Codec::canonical_json( $actor ) );
		$time  = (string) ( isset( $changes['ts'] ) ? $changes['ts'] : time() );
		$nonce = Codec::random_id();

		$signed = implode(
			"\n",
			array(
				'TL-AGENT-1',
				'POST',
				isset( $changes['audience'] ) ? $changes['audience'] : AgentSite::HOME,
				AgentSite::ROUTE,
				(string) get_current_blog_id(),
				$grant['id'],
				$this->key['id'],
				$time,
				$nonce,
				$operation,
				$actor,
				hash( 'sha256', $body ),
			)
		);
		$secret = isset( $changes['sign_with'] ) ? $changes['sign_with'] : $this->key['secret'];

		return array(
			'headers' => array(
				'Content-Type'   => 'application/json',
				'X-TL-Grant'     => $grant['id'],
				'X-TL-Key'       => $this->key['id'],
				'X-TL-Timestamp' => $time,
				'X-TL-Nonce'     => $nonce,
				'X-TL-Actor'     => $actor,
				'X-TL-Op'        => $operation,
				'X-TL-Signature' => Codec::b64url_encode( sodium_crypto_sign_detached( $signed, $secret ) ),
			),
			'body'    => $body,
		);
	}

	/**
	 * Signs a call and sends it.
	 *
	 * @param array  $grant     Grant.
	 * @param string $operation Operation.
	 * @param array  $input     Input.
	 * @param array  $changes   See sign().
	 *
	 * @return array{0: int, 1: mixed, 2: string} HTTP status, decoded body and raw body.
	 */
	protected function call( array $grant, string $operation = 'tl-environment', array $input = array(), array $changes = array() ): array {
		return AgentSite::call( $this->sign( $grant, $operation, $input, $changes ) );
	}

	/**
	 * Fails unless a call was refused with this status and code.
	 *
	 * @param int    $status Expected HTTP status.
	 * @param string $code   Expected code.
	 * @param array  $answer Answer of the call.
	 */
	protected function assert_refused( $status, $code, array $answer ) {
		$this->assertSame( array( $status, $code ), array( $answer[0], isset( $answer[1]['code'] ) ? $answer[1]['code'] : 'answered' ) );
		$this->assertFalse( $answer[1]['ok'] );
	}

	/**
	 * Fails unless a call was answered.
	 *
	 * @param array $answer Answer of the call.
	 */
	protected function assert_answered( array $answer ) {
		$this->assertSame( 200, $answer[0], $answer[2] );
		$this->assertTrue( $answer[1]['ok'] );
	}

	/**
	 * Runs code once, before a statement is sent to the database.
	 *
	 * @param string        $pattern Matches the statement.
	 * @param callable|null $before  Code. Without it, the database answers the statement with an error.
	 */
	protected function before_statement( $pattern, $before = null ) {
		$GLOBALS['wpdb']->suppress_errors( true );

		add_filter(
			'query',
			$listen = static function ( $query ) use ( &$listen, $pattern, $before ) {
				if ( ! preg_match( $pattern, $query ) ) {
					return $query;
				}

				remove_filter( 'query', $listen );

				if ( ! $before ) {
					return 'THE DATABASE CANCELS THIS';
				}

				call_user_func( $before, $query );

				return $query;
			}
		);
	}

	/**
	 * Sends signed calls at the same time, each from a PHP process of its own.
	 *
	 * @param array[]       $calls  Signed calls.
	 * @param callable|null $during Runs once the first call's operation has started.
	 *
	 * @return array[] The answer to each call: HTTP status, decoded body and raw body.
	 */
	protected function call_at_once( array $calls, $during = null ): array {
		$processes = array();

		foreach ( $calls as $i => $signed ) {
			$processes[ $i ] = new AgentProcess( 'call' );
		}

		foreach ( $calls as $i => $signed ) {
			$processes[ $i ]->give( $signed );
		}

		if ( $during ) {
			$this->wait_for_event( $calls[0]['headers']['X-TL-Grant'], 'intent' );
			call_user_func( $during );
		}

		$answers = array();

		foreach ( $processes as $i => $process ) {
			$answers[ $i ] = $process->answer();
		}

		return $answers;
	}

	/**
	 * Waits until an event is in a grant's call log.
	 *
	 * @param string $grant_id Grant.
	 * @param string $kind     Kind of event.
	 */
	private function wait_for_event( string $grant_id, string $kind ) {
		$give_up_at = microtime( true ) + 20;

		while ( ! $this->events( $grant_id, $kind ) ) {
			if ( microtime( true ) > $give_up_at ) {
				$this->fail( "No {$kind} event within 20 seconds." );
			}

			usleep( 20000 );
		}
	}

	/**
	 * A grant's row.
	 *
	 * @param string $id Grant.
	 *
	 * @return array
	 */
	protected function grant_row( string $id ): array {
		return (array) $this->agent->grants()->get( $id );
	}

	/**
	 * Changes a grant's row.
	 *
	 * @param string $id      Grant.
	 * @param array  $changes Columns.
	 */
	protected function change_grant( string $id, array $changes ) {
		global $wpdb;

		$wpdb->update( $this->agent->storage()->table( 'grants' ), $changes, array( 'id' => $id ) );
	}

	/**
	 * A grant's events, oldest first.
	 *
	 * @param string $grant_id Grant.
	 * @param string $kind     Only events of this kind.
	 *
	 * @return array[]
	 */
	protected function events( string $grant_id, string $kind = '' ): array {
		global $wpdb;

		$table  = $this->agent->storage()->table( 'events' );
		$events = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE grant_id = %s ORDER BY created_at, kind", $grant_id ), ARRAY_A );

		if ( '' === $kind ) {
			return $events;
		}

		return array_values( wp_list_filter( $events, array( 'kind' => $kind ) ) );
	}

	/**
	 * A grant's events as text, such as `end(customer)`.
	 *
	 * @param string $grant_id Grant.
	 *
	 * @return string[]
	 */
	protected function event_names( string $grant_id ): array {
		$names = array();

		foreach ( $this->events( $grant_id ) as $event ) {
			$names[] = $event['kind'] . ( '' === $event['result_status'] ? '' : '(' . $event['result_status'] . ')' );
		}

		return $names;
	}

	/**
	 * Counts a grant's rows in an agent table.
	 *
	 * @param string $table    Table: admissions, slots or events.
	 * @param string $grant_id Grant.
	 * @param string $where    SQL condition.
	 *
	 * @return int
	 */
	protected function count_rows( string $table, string $grant_id, string $where = '1 = 1' ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->agent->storage()->table( $table )} WHERE grant_id = %s AND {$where}", $grant_id ) );
	}

	/**
	 * Presses the Grant button of the Grant Support Access page: grants support access, or extends it.
	 *
	 * @param string[]|null $operations Ticked actions of the agent box, or null when the box is not ticked.
	 * @param int           $inactivity Chosen inactivity limit.
	 *
	 * @return array|\WP_Error
	 */
	protected function grant_support_access( $operations = null, int $inactivity = DAY_IN_SECONDS ) {
		$this->fill_grant_form( $operations, $inactivity );
		add_filter( 'wp_doing_ajax', '__return_true' );

		$result = $this->client->grant_access();

		remove_filter( 'wp_doing_ajax', '__return_true' );
		$_POST    = array();
		$_REQUEST = array();

		return $result;
	}

	/**
	 * Presses "Allow AI agent access", the button of the agent box while support access is active.
	 *
	 * @param string[] $operations Ticked actions.
	 *
	 * @return array{success: bool, data: array}|null The site's answer. Null when nothing answered.
	 */
	protected function allow_agent( array $operations = array( 'tl-environment' ) ) {
		$this->fill_grant_form( $operations );

		$stop = static function () {
			return static function () {
				throw new \WPDieException( '' );
			};
		};

		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $stop );
		ob_start();

		try {
			do_action( 'wp_ajax_tl_' . AgentSite::NS . '_allow_agent' );
		} catch ( \WPDieException $stopped ) {
			unset( $stopped );
		}

		$answer = json_decode( (string) ob_get_clean(), true );

		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $stop );
		$_POST    = array();
		$_REQUEST = array();

		return $answer;
	}

	/**
	 * Fills in the fields the Grant button sends.
	 *
	 * @param string[]|null $operations Ticked actions, or null when the agent box is not ticked.
	 * @param int           $inactivity Chosen inactivity limit.
	 */
	protected function fill_grant_form( $operations, int $inactivity = DAY_IN_SECONDS ) {
		$_POST = array( '_nonce' => wp_create_nonce( 'tl_nonce-' . get_current_user_id() ) );

		if ( null !== $operations ) {
			$_POST['tl_agent'] = array(
				'enabled'    => '1',
				'operations' => $operations,
				'inactivity' => (string) $inactivity,
			);
		}

		$_REQUEST = $_POST;
	}

	/**
	 * Grants support access with the agent box ticked.
	 *
	 * @param string[] $operations Ticked actions.
	 * @param int      $inactivity Chosen inactivity limit.
	 *
	 * @return array The agent grant's row.
	 */
	protected function grant_with_agent( array $operations = array( 'tl-environment' ), int $inactivity = DAY_IN_SECONDS ): array {
		$granted = $this->grant_support_access( $operations, $inactivity );

		$this->assertIsArray( $granted, is_wp_error( $granted ) ? $granted->get_error_message() : '' );

		$row = $this->agent->grants()->open_for_support( $this->support_id() );

		$this->assertIsArray( $row, 'The support login has an open agent grant.' );

		return $row;
	}

	/**
	 * The site's support users.
	 *
	 * @return SupportUser
	 */
	protected function support(): SupportUser {
		return new SupportUser( $this->agent->config(), new Logging( $this->agent->config() ) );
	}

	/**
	 * Identifier of the support login.
	 *
	 * @return string
	 */
	protected function support_id(): string {
		return (string) $this->support()->get_user_identifier( $this->support()->get_first() );
	}

	/**
	 * Posts one of the agent forms of the Grant Support Access page.
	 *
	 * @param string $action   Action.
	 * @param string $grant_id Grant.
	 * @param array  $fields   Other fields.
	 *
	 * @return string Where the site redirects to.
	 */
	protected function post_agent_form( string $action, string $grant_id = '', array $fields = array() ): string {
		$_POST = array_merge(
			array(
				'action'          => 'trustedlogin_agent_' . AgentSite::NS,
				'tl_agent_action' => $action,
				'grant_id'        => $grant_id,
				'_wpnonce'        => wp_create_nonce( 'trustedlogin_agent_' . AgentSite::NS . '_' . $action . '_' . $grant_id ),
			),
			$fields
		);

		$_REQUEST = $_POST;

		// As wp-admin/admin-post.php does.
		$location = $this->redirect_of(
			static function () {
				do_action( is_user_logged_in() ? "admin_post_{$_POST['action']}" : "admin_post_nopriv_{$_POST['action']}" );
			}
		);

		$_POST    = array();
		$_REQUEST = array();

		return $location;
	}

	/**
	 * Runs code that redirects and ends the request.
	 *
	 * @param callable $callback Code.
	 *
	 * @return string The address, or an empty string when it did not redirect.
	 */
	protected function redirect_of( callable $callback ): string {
		$stop = static function ( $location ) {
			throw new AgentRedirect( $location );
		};

		add_filter( 'wp_redirect', $stop, 1 );

		try {
			call_user_func( $callback );
			$location = '';
		} catch ( AgentRedirect $redirect ) {
			$location = $redirect->getMessage();
		}

		remove_filter( 'wp_redirect', $stop, 1 );

		return $location;
	}

	/**
	 * A request link as the Connector signs it.
	 *
	 * @param array      $changes Changes to its payload.
	 * @param array|null $key     Key that signs it. Default: the vendor's active key.
	 *
	 * @return array{req: string, sig: string, payload: array}
	 */
	protected function request_link( array $changes = array(), ?array $key = null ): array {
		$key     = $key ? $key : $this->key;
		$payload = array_merge(
			array(
				'actor_type'       => 'bot',
				'audience'         => AgentSite::HOME,
				'duration_minutes' => 60,
				'expires_at'       => time() + HOUR_IN_SECONDS,
				'key_id'           => $key['id'],
				'ns'               => AgentSite::NS,
				// tl-site-health and tl-php-errors are offered only on a single site.
				'operations'       => is_multisite() ? array( 'tl-environment', 'tl-plugins', 'get-settings' ) : array( 'tl-environment', 'tl-plugins', 'tl-site-health', 'tl-php-errors', 'get-settings' ),
				'reason'           => 'Customer reports the settings page is blank',
				'reference'        => 'TICKET-LINK',
				'request_id'       => Codec::random_id(),
				'run_ref'          => Codec::random_id(),
				'v'                => 1,
				'vendor_website'   => 'https://tl-vendor.test',
			),
			$changes
		);
		$req     = Codec::b64url_encode( Codec::canonical_json( $payload ) );

		return array(
			'req'     => $req,
			'sig'     => Codec::b64url_encode( sodium_crypto_sign_detached( "TL-AGENT-LINK-1\n" . $req, $key['secret'] ) ),
			'payload' => $payload,
		);
	}

	/**
	 * Grants agent access from a request link that was already checked.
	 *
	 * @param array $changes Changes to the link.
	 *
	 * @return array|\WP_Error The agent grant's row.
	 */
	protected function grant_from_link( array $changes = array() ) {
		return $this->agent->grant(
			array_merge(
				array(
					'operations'       => array( 'tl-environment' ),
					'request_id'       => Codec::random_id(),
					'run_ref'          => Codec::random_id(),
					'reference'        => 'TICKET-LINK',
					'actor_type'       => 'bot',
					'duration_minutes' => 72 * 60,
					'key_id'           => $this->key['id'],
					'key_pub'          => $this->key['public_key'],
				),
				$changes
			),
			array( 'tl-environment' ),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Collects what the site sends to the vendor directly instead of sending it.
	 *
	 * @param \WP_Error|null $failure What each delivery answers instead of success.
	 *
	 * @return AgentDelivery
	 */
	protected function collect_deliveries( $failure = null ): AgentDelivery {
		$delivery          = new AgentDelivery();
		$delivery->failure = $failure;

		add_filter(
			'trustedlogin/' . AgentSite::NS . '/agent/delivery',
			static function () use ( $delivery ) {
				return $delivery;
			}
		);

		return $delivery;
	}
}
