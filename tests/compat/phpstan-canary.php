<?php
/**
 * Calls a function that WordPress 4.1 doesn't have. phpstan.neon expects exactly one error here.
 *
 * @package TrustedLogin\Client
 */

wp_doing_ajax();
