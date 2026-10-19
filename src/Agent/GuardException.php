<?php
/**
 * Thrown when the read-only guard aborts an operation.
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin\Agent;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Aborts guarded operation code.
 */
final class GuardException extends \RuntimeException {
}
