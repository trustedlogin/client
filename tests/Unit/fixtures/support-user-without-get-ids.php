<?php
/**
 * SupportUser as an SDK older than 1.12.0 declares it: without get_ids().
 *
 * @package TrustedLogin\Client
 */

namespace TrustedLogin;

final class SupportUser {

	public $user_identifier_meta_key = 'tl_unit-ns_id';

	public function __construct( $config, $logging ) {}
}
