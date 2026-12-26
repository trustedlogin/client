<?php
/**
 * Calls a function that WordPress 5.7 doesn't have. phpstan-agent.neon expects exactly one error here.
 *
 * @package TrustedLogin\Client
 */

wp_is_block_theme();
