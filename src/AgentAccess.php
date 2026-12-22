<?php
/**
 * Class AgentAccess
 *
 * @package TrustedLogin\Client
 *
 * @copyright 2026 Katz Web Services, Inc.
 */

namespace TrustedLogin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ends and removes agent access from code that runs without the agent module.
 *
 * Support access also ends on sites where TrustedLogin or agent access is turned off. This class needs no
 * {@see Client}, and loads agent code only on sites that can run it.
 *
 * @since 1.13.0
 */
final class AgentAccess {

	/**
	 * Namespace.
	 *
	 * @since 1.13.0
	 *
	 * @var string
	 */
	private $ns;

	/**
	 * AgentAccess constructor.
	 *
	 * @since 1.13.0
	 *
	 * @param string $ns Namespace.
	 */
	public function __construct( $ns ) {
		$this->ns = $ns;
	}

	/**
	 * Returns the agent tables of the current site, or null when it has none or can't run agent access.
	 *
	 * @since 1.13.0
	 *
	 * @return Agent\Storage|null
	 */
	private function get_storage() {

		// An older Client can be loaded when two plugins share a PHP prefix.
		$is_supported = method_exists( __NAMESPACE__ . '\Client', 'agent_supported' ) && Client::agent_supported();

		if ( ! $is_supported ) {
			return null;
		}

		$storage = new Agent\Storage( $this->ns );

		return $storage->installed() ? $storage : null;
	}

	/**
	 * Ends the agent access that was granted with a support login. Call it before anything that can wait or fail.
	 *
	 * @since 1.13.0
	 *
	 * @param string $identifier The support user's identifier or its hash, or "all" for every support user.
	 */
	public function end( $identifier ) {

		$storage = $this->get_storage();

		if ( ! $storage ) {
			return;
		}

		$support_id = strlen( $identifier ) > 32 ? Encryption::hash( $identifier ) : $identifier;

		if ( is_string( $support_id ) ) {
			$grants = new Agent\Grants( $storage, new Agent\Ledger( $storage ) );
			$grants->end_with_support( $support_id, get_current_user_id() );
		}
	}

	/**
	 * Runs the hourly job of the agent module on a site that has its tables.
	 *
	 * @since 1.13.0
	 *
	 * @param Config  $config  Config instance.
	 * @param Logging $logging Logging instance.
	 */
	public function maintain( Config $config, Logging $logging ) {

		if ( $this->get_storage() ) {
			$agent = new Agent\Agent( $config, $logging, new Remote( $config, $logging ) );
			$agent->cron();
		}
	}

	/**
	 * Ends all agent access on the current site and removes what it stored, unless another installed plugin uses it.
	 *
	 * @since 1.13.0
	 *
	 * @return int Tables dropped.
	 */
	public function uninstall() {

		$storage = $this->get_storage();

		if ( ! $storage ) {
			return 0;
		}

		$grants = new Agent\Grants( $storage, new Agent\Ledger( $storage ) );
		$grants->end_all( 'support access ended' );

		$removed = $storage->uninstall();

		return $removed['tables'];
	}
}
