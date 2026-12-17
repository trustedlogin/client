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
- `composer test:compat` Runs the SDK on WordPress 4.1, 4.4 and 4.5 (needs Docker)
- `composer test:compat:static` Finds calls to functions that WordPress 4.1 doesn't have

#### WordPress 4.5+ support

By default, TrustedLogin supports WordPress 5.2 or newer; this is the first version that includes the Sodium cryptography library. To support earlier versions of WordPress, add the following libraries to your Composer `require` definitions:

```json
"paragonie/random_compat": "<9.99",
"paragonie/sodium_compat": "^1.12"
```

With those libraries:

- **WordPress 4.5 or newer:** customers can grant, extend and revoke support access.
- **WordPress 4.1 to 4.4:** support access is removed when it expires, when it is revoked and when your plugin calls `Client::uninstall()`. New access can't be granted; the Grant Access screen asks the admin to update WordPress.

After starting the Client, check availability before showing your own Grant Access link. When plugins share a PHP namespace, an older Client may load first. This example hides the link if the loaded version lacks the check.

```php
$show_grant_link = is_callable( array( '\TrustedLogin\Client', 'is_available' ) )
	&& \TrustedLogin\Client::is_available( $config );
```

Use your plugin's PHP prefix if you bundle a prefixed Client. A disabled integration or a missing encryption requirement hides the link. Keep starting the Client so it can remove expired users.

### Revoking access

Call `$client->revoke_access( $identifier )` to end a grant from a scheduled job. WordPress also uses the `access/revoke` action for expiry timers. During cron, the timer leaves an extended grant in place.

The local account is removed during the request. WP-Cron normally sends the notification to TrustedLogin on a later visit. If cron stalls, a site administrator's visit can deliver pending notifications once the hourly cleanup is overdue. Sites that need immediate notification can use the following filter before starting the Client. Replace `my-vendor` with the integration namespace.

```php
add_filter( 'trustedlogin/my-vendor/defer_revoke', '__return_false' );
```

With this filter the request waits for TrustedLogin to respond. A failed notification still enters the retry queue.
