![TrustedLogin_TrustedLogin Logo Horizontal](https://user-images.githubusercontent.com/870979/234620734-0dbe5771-7b45-45e2-a68f-428dd92f9a3a.svg)

# TrustedLogin SDK

**[Download the Latest Version](https://github.com/trustedlogin/client/archive/refs/heads/main.zip)**

Easily and securely log in to your customers sites when providing support.

### [🔍 See the Changelog](https://github.com/trustedlogin/client/blob/main/CHANGELOG.md)

### [📖 Read the Documentation](https://trustedlogin.github.io/docs/Client/intro)

### Requirements:

- PHP 5.3.0 or greater
- WordPress 5.2 or greater

### Local Development And Testing

Make sure to install [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/) globally first by running `npm -g i @wordpress/env`.

- Start local dev
	- `wp-env start`
- Stop local dev
	- `wp-env stop`

### Running linting and tests

- `composer lint` Checks for any linting errors
- `composer format` Fixes any code that is able to be automatically fixed
- `composer test` Runs PHPUnit tests
- `composer phpstan` Runs PHPStan static analysis
- `composer test:compat` Runs the SDK on WordPress 4.1, 4.4, 4.5 and 5.7 with PHP 5.6 (needs Docker)
- `composer test:compat:static` Finds calls to functions that WordPress 4.1 doesn't have, or 5.7 for agent access

#### WordPress 4.5+ support

By default, TrustedLogin supports WordPress 5.2 or newer; this is the first version that includes the Sodium cryptography library. To support earlier versions of WordPress, add the following libraries to your Composer `require` definitions:

```json
"paragonie/random_compat": "<9.99",
"paragonie/sodium_compat": "^1.12"
```

With those libraries:

- **WordPress 4.5 or newer:** customers can grant, extend and revoke support access.
- **WordPress 4.1 to 4.4:** support access is removed when it expires, when it is revoked and when your plugin calls `Client::uninstall()`. New access can't be granted; the Grant Access screen asks the admin to update WordPress.

Start the Client inside a try block so a startup exception leaves your Grant Access link hidden. With initialization enabled and a nonempty namespace, the Client registers cleanup hooks before checking availability. When plugins share a PHP namespace, an older Client may load first. This example hides the link if the loaded version lacks the check.

```php
$show_grant_link = false;
try {
	$client = new \TrustedLogin\Client( $config );
	$show_grant_link = is_callable( array( '\TrustedLogin\Client', 'is_available' ) )
		&& \TrustedLogin\Client::is_available( $config );
} catch ( \Exception $exception ) {
	// Continue loading the plugin with the grant link hidden.
}
```

Use your plugin's PHP prefix if you bundle a prefixed Client. An invalid configuration, a disabled integration or a missing encryption requirement hides the link. Keep starting the Client so it can remove expired users.

### Agent access

A customer can let your support team's AI agent, or a bot you run, call actions that read data on their site. It is off until you turn it on. It requires PHP 7.2, WordPress 5.7 and HTTPS on the customer's site, and TrustedLogin Connector 2.2.0 or newer on yours.

- [Agent access](docs/agent-access.md): turn it on, write an action, test it.
- [Text for your plugin's readme](docs/external-services.md): what TrustedLogin sends, to whom and when. WordPress.org asks for it, also when you don't use agent access.

### Revoking access

Call `$client->revoke_access( $identifier )` to end a grant from a scheduled job. The `access/revoke` action also revokes an individual grant during cron. SDK timers pass a second argument, `'expiry'`, so they can skip a grant that has been extended.

The Client tries to notify TrustedLogin during the revoke request. Page requests use a three-second HTTP timeout. Background cron uses the standard 15-second timeout. A failed request goes into the retry queue and local removal continues. Only an HTTP 404 with the service's `grant_expired` code confirms expiry. Other 404 responses still go into the queue, including when the service has already pruned a grant.

If your integration loads on cron requests and you want WP-Cron to handle the first attempt too, add this filter before starting the Client. Replace `my-vendor` with your namespace.

```php
add_filter( 'trustedlogin/my-vendor/defer_revoke', '__return_true' );
```

If cron stalls, an administrator visit can recover overdue or missing jobs. Recovery removes eligible expired users locally and attempts at most one DELETE to TrustedLogin per page across integrations, with a three-second HTTP timeout. The rest stay queued for cron or later administrator visits. A manual revoke makes its own request. Configured vendor webhooks run separately and can add time to the page load.

If the integration requires HTTPS, a cron process that lacks HTTPS leaves the queue intact. A later HTTPS admin request can deliver the notices. If the queue write fails, the Client tries a separate site option. If delivery and both writes fail, the Client fires `trustedlogin/{namespace}/revoke_notification_failed` with the local user ID. The revoke result still describes local removal.

The Client allows five retries after the first failure. If all fail, it logs the failure and drops the notification. The dashboard can then show access until the grant expires. Deferred notices also need another request with the integration active.

### Extending access

The Client cancels pending revokes before extending a grant. If a revoke is already in progress or the queue cannot confirm cancellation, the extension returns `revoke_cancellation_failed`. Retry after refreshing the page. If the revoke completed, grant access again. A manual revoke that overlaps an extension returns `revoke_in_progress`. The Client can still process unrelated grants.

If the extension cannot be saved at TrustedLogin, the Client removes the support user the way a revoke does, queues a revoke for the grant and fires `trustedlogin/{namespace}/access/revoked`, which sends the configured vendor webhook. This covers an error from TrustedLogin and a request the Client could not prepare, such as a vendor public key it could not fetch. If the queue cannot store the revoke, the Client fires `trustedlogin/{namespace}/revoke_notification_failed` without a delivery attempt.

Existing WordPress sessions keep their original end time. The agent signs in again through the Connector after that time. The extension itself consumes no login. The next sign-in counts against the team's limit and may incur an overage, including on plans that count the first login per grant.

An older grant keeps the expiry saved on the site. On sites outside UTC, the remaining time displayed for that grant may change even though its stored cutoff stays the same. If the dashboard and WordPress disagree, revoke and grant access again or explicitly extend the grant. Both actions use UTC for the new expiry.
