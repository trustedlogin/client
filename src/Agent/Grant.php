<?php
/**
 * Read-only view of a grant, passed to operation callables.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The subject of an agent call. Operations check the grant, not a user.
 */
final class Grant {

	/**
	 * Grant row.
	 *
	 * @var array
	 */
	private $row;

	/**
	 * Actor claim of the current call.
	 *
	 * @var array
	 */
	private $actor;

	/**
	 * Constructor.
	 *
	 * @param array $row   Grant row.
	 * @param array $actor Actor claim.
	 */
	public function __construct( array $row, array $actor = array() ) {
		$this->row   = $row;
		$this->actor = $actor;
	}

	/**
	 * Grant id.
	 *
	 * @return string
	 */
	public function id(): string {
		return (string) $this->row['id'];
	}

	/**
	 * Site the grant is for.
	 *
	 * @return int
	 */
	public function blog_id(): int {
		return (int) $this->row['blog_id'];
	}

	/**
	 * Support reference the vendor sent with the request.
	 *
	 * @return string
	 */
	public function reference(): string {
		return (string) $this->row['reference'];
	}

	/**
	 * Granted operation names.
	 *
	 * @return string[]
	 */
	public function operations(): array {
		$map = json_decode( (string) $this->row['operations'], true );

		return is_array( $map ) ? array_keys( $map ) : array();
	}

	/**
	 * Whether an operation is granted.
	 *
	 * @param string $name Operation name.
	 *
	 * @return bool
	 */
	public function allows( string $name ): bool {
		return in_array( $name, $this->operations(), true );
	}

	/**
	 * Expiry time.
	 *
	 * @return int
	 */
	public function expires_at(): int {
		return (int) $this->row['expires_at'];
	}

	/**
	 * Actor claim of the current call: type, id, run, connector_user.
	 *
	 * @return array
	 */
	public function actor(): array {
		return $this->actor;
	}
}
