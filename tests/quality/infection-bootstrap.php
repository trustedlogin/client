<?php
/**
 * Lets Infection load the classes in src/ without WordPress.
 *
 * Every file in src/ exits when ABSPATH is not defined.
 *
 * @package Trustedlogin_Client
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
