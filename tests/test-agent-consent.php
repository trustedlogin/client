<?php
/**
 * Who may allow agent access on a site.
 *
 * @package TrustedLogin\Client
 */

use TrustedLogin\Tests\Helpers\AgentSite;
use TrustedLogin\Tests\Helpers\AgentTestCase;

require_once __DIR__ . '/Helpers/AgentTestCase.php';

/**
 * Only the customer allows agent access. A support login can stop it.
 *
 * @group agent
 */
class TrustedLoginAgentConsentTest extends AgentTestCase {

	/**
	 * Logs in as the support login of a vendor whose support role is Administrator.
	 *
	 * @param string $ns Namespace of that vendor.
	 *
	 * @return int User ID.
	 */
	private function log_in_as_support( $ns = AgentSite::NS ) {
		if ( AgentSite::NS === $ns ) {
			$user = $this->support()->get_first();
		} else {
			$user = self::factory()->user->create_and_get();
			update_user_option( $user->ID, "tl_{$ns}_id", str_repeat( 'a', 32 ), true );
			update_user_option( $user->ID, "tl_{$ns}_site_hash", str_repeat( 'b', 64 ), true );
		}

		$user->set_role( 'administrator' );

		// On a network only super admins can create users.
		if ( is_multisite() ) {
			grant_super_admin( $user->ID );
		}

		wp_set_current_user( $user->ID );

		return $user->ID;
	}

	/**
	 * @dataProvider vendors
	 */
	public function test_a_support_login_cannot_resume_agent_access( $ns ) {
		$grant = $this->grant_with_agent();
		$this->post_agent_form( 'pause', $grant['id'] );

		$this->log_in_as_support( $ns );
		$page = $this->agent->screen()->top_html( array(), '' );
		$this->post_agent_form( 'resume', $grant['id'] );

		$this->assertStringNotContainsString( 'tl_agent_resume', $page );
		$this->assertStringContainsString( 'tl_agent_end', $page );
		$this->assertSame( 'paused', $this->grant_row( $grant['id'] )['status'] );

		wp_set_current_user( 1 );
		$this->post_agent_form( 'resume', $grant['id'] );

		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'], 'The customer can.' );
	}

	public function vendors() {
		return array(
			'this vendor'    => array( AgentSite::NS ),
			'another vendor' => array( 'other-vendor' ),
		);
	}

	public function test_a_support_login_cannot_allow_actions() {
		$grant = $this->grant_with_agent();

		$this->log_in_as_support();
		$this->assertTrue( current_user_can( 'create_users' ), 'It can press the Grant button.' );
		$this->grant_support_access( array( 'tl-environment', 'tl-plugins' ) );

		$this->assertSame( '', $this->agent->screen()->grant_option_html() );
		$this->assertSame( 'active', $this->grant_row( $grant['id'] )['status'] );
		$this->assertCount( 1, $this->agent->grants()->all() );
	}

	public function test_a_support_login_cannot_approve_a_request_link() {
		$this->collect_deliveries();
		$this->grant_support_access();
		$this->log_in_as_support();

		$link           = $this->request_link();
		$_GET['tl_req'] = $link['req'];
		$_GET['tl_sig'] = $link['sig'];

		$this->assertStringNotContainsString( 'tl_agent_grant', $this->agent->screen()->request_panel_html() );

		try {
			$this->post_agent_form(
				'grant',
				'',
				array(
					'tl_req'     => $link['req'],
					'tl_sig'     => $link['sig'],
					'operations' => array( 'tl-environment' ),
				)
			);
		} catch ( WPDieException $stopped ) {
			$this->assertStringContainsString( 'You do not have permission', $stopped->getMessage() );
		}

		$this->assertCount( 0, $this->agent->grants()->all() );
	}

	public function test_a_support_login_can_pause_and_end_agent_access() {
		$grant   = $this->grant_with_agent();
		$user_id = $this->log_in_as_support();

		$this->post_agent_form( 'pause', $grant['id'] );
		$this->assertSame( 'paused', $this->grant_row( $grant['id'] )['status'] );

		$this->post_agent_form( 'end', $grant['id'] );
		$this->assertSame( 'ended', $this->grant_row( $grant['id'] )['status'] );

		foreach ( array( 'pause', 'end' ) as $kind ) {
			$event = $this->events( $grant['id'], $kind )[0];

			$this->assertSame( array( 'user', (string) $user_id ), array( $event['actor_type'], $event['actor_id'] ) );
		}
	}

	public function test_the_site_keeps_the_words_the_customer_agreed_to() {
		$grant  = $this->grant_with_agent( array( 'get-settings' ) );
		$record = json_decode( $this->events( $grant['id'], 'grant' )[0]['body'], true );

		$this->assertSame( 'Example AI', $record['ai_provider'] );
		$this->assertSame( 'any', $record['actor_policy'] );
		$this->assertSame(
			array(
				'description' => 'The site title and time zone. Nothing else.',
				'hash'        => json_decode( $grant['operations'], true )['get-settings'],
				'label'       => 'Read Acme settings',
				'sensitive'   => false,
				'warning'     => '',
			),
			$record['operations']['get-settings']
		);

		$event = $this->events( $grant['id'], 'grant' )[0];

		$this->assertSame( array( 'user', '1' ), array( $event['actor_type'], $event['actor_id'] ) );
	}

	public function test_an_action_with_translated_fields_works_in_the_language_of_the_site() {
		add_action(
			'trustedlogin/acme-support/agent/register_operations',
			static function ( $registrar ) {
				$title = 'de_DE' === determine_locale() ? 'Titel der Website' : 'Site title';

				$registrar->add(
					'read-title',
					array(
						'label'         => $title,
						'output_schema' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'properties'           => array(
								'title' => array(
									'type'        => 'string',
									'description' => $title,
								),
							),
						),
						'permission'    => '__return_true',
						'execute'       => static function () use ( $title ) {
							return array( 'title' => $title );
						},
					)
				);
			}
		);

		// The administrator reads WordPress in German. A call has no user.
		$german = static function () {
			return 'de_DE';
		};
		add_filter( 'determine_locale', $german );
		$this->client = AgentSite::start();
		$this->agent  = AgentSite::agent();
		$grant        = array_merge( $this->grant_with_agent( array( 'read-title' ) ), array( 'run_ref' => 'run-1' ) );

		remove_filter( 'determine_locale', $german );
		$this->client = AgentSite::start();
		$this->agent  = AgentSite::agent();
		$answer       = $this->call( $grant, 'read-title' );

		$this->assertSame( 200, $answer[0], $answer[2] );
		$this->assertSame( 'Site title', $answer[1]['result']['title'] );
	}

	public function test_an_action_that_became_sensitive_is_refused_until_the_customer_allows_it_again() {
		$sensitive = false;
		add_action(
			'trustedlogin/acme-support/agent/register_operations',
			static function ( $registrar ) use ( &$sensitive ) {
				$registrar->add(
					'read-orders',
					array(
						'label'         => 'Read orders',
						'sensitive'     => $sensitive,
						'output_schema' => array(
							'type'                 => 'object',
							'additionalProperties' => false,
						),
						'permission'    => '__return_true',
						'execute'       => '__return_empty_array',
					)
				);
			}
		);

		$this->client = AgentSite::start();
		$this->agent  = AgentSite::agent();
		$before       = array_merge( $this->grant_with_agent( array( 'read-orders' ) ), array( 'run_ref' => 'run-1' ) );

		$this->assertSame( 200, $this->call( $before, 'read-orders' )[0] );

		// The vendor's plugin is updated.
		$sensitive    = true;
		$this->client = AgentSite::start();
		$this->agent  = AgentSite::agent();

		$this->assertSame( 'operation_changed', $this->call( $before, 'read-orders' )[1]['code'] );

		$after = array_merge( $this->grant_with_agent( array( 'read-orders' ) ), array( 'run_ref' => 'run-1' ) );

		$this->assertSame( 200, $this->call( $after, 'read-orders' )[0] );
	}

	/**
	 * @dataProvider ways_a_person_changes_access
	 */
	public function test_the_log_records_who_changed_agent_access( $kind, $change ) {
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$grant = $this->grant_with_agent();

		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}

		if ( 'resume' === $kind ) {
			$this->post_agent_form( 'pause', $grant['id'] );
		}

		wp_set_current_user( $admin );
		call_user_func( $change->bindTo( $this, self::class ), $grant['id'] );

		$event = $this->events( $grant['id'], $kind )[0];

		$this->assertSame( array( 'user', (string) $admin ), array( $event['actor_type'], $event['actor_id'] ) );
	}

	public function ways_a_person_changes_access() {
		$post = function ( $action ) {
			return function ( $id ) use ( $action ) {
				$this->post_agent_form( $action, 'end_all' === $action ? '' : $id );
			};
		};

		return array(
			'Pause'                 => array( 'pause', $post( 'pause' ) ),
			'Resume'                => array( 'resume', $post( 'resume' ) ),
			'End'                   => array( 'end', $post( 'end' ) ),
			'End all agent access'  => array( 'end', $post( 'end_all' ) ),
			'Revoke support access' => array(
				'end',
				function () {
					$this->client->revoke_access( $this->support_id() );
				},
			),
			'Revoke all access'     => array(
				'end',
				function () {
					do_action( 'trustedlogin/acme-support/access/revoke', 'all' );
				},
			),
		);
	}

	public function test_the_log_names_nobody_when_the_site_ends_access() {
		$grant = $this->grant_with_agent();
		$this->change_grant( $grant['id'], array( 'expires_at' => time() - 1 ) );

		$this->agent->cron();

		$event = $this->events( $grant['id'], 'end' )[0];

		$this->assertSame( array( 'expired', '', '' ), array( $event['result_status'], $event['actor_type'], $event['actor_id'] ) );
	}
}
