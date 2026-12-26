## develop

#### 🚀 Added

- Agent access: a customer can let your support team's AI agent, or a bot you run, call actions that read data on their site. You list what the agent can read of your plugin or write your own actions, and the Client brings four of its own. The customer ticks the ones they allow on the Grant Support Access page, where they also see the names in the database of what you listed. They read every call in a log there, and can pause or end access at any time. Everything you list or write starts unticked. Access ends with support access, and after 72 hours at most. It pauses after a time without use that the customer chooses, counted from the agent's first action. A bot needs a code that the customer reads on that page and sends you with the access key. It is off until you turn it on. It requires PHP 7.2, WordPress 5.7 and HTTPS on the customer's site, and TrustedLogin Connector 2.2.0 or newer on yours.
- [Text for the "External services" part of your plugin's readme](docs/external-services.md), which WordPress.org asks for. It says what TrustedLogin sends, to whom and when, with and without agent access.

#### 🛠 Changed

- Reading settings unrelated to assets skips unnecessary WordPress plugin URL lookups.
- A support agent's login ends when access expires; if access is extended while they are logged in, they log in again at the original end time.
- Expired support access is also removed on sites where TrustedLogin is turned off with a constant or the server doesn't meet the encryption requirements.
- Revoking support access gives TrustedLogin three seconds to respond before local removal continues. Failed requests are retried. Vendors can opt in to background delivery.

#### 🐛 Fixed

- The dashboard shows the already-signed-in message once when several integrations use the same Client library.
- New and extended grants use the same UTC expiry in WordPress and TrustedLogin, including on sites with a timezone offset.
- Scheduled cleanup respects the latest access extension. WordPress keeps the expiry even if it cannot schedule cleanup.
- New and extended grants keep the ID needed to notify TrustedLogin if the encryption library becomes unavailable. The Client stops retrying when the service confirms expiry with `grant_expired`.
- When cron stalls, an administrator visit removes expired users and attempts at most one revoke request to TrustedLogin across integrations. Remaining requests stay queued.
- Admin recovery can deliver a notification when WordPress cannot start its cron request. Hourly cleanup also recovers missing retry events.
- A fallback option preserves notifications if the main queue cannot be written. Integrations can listen for `trustedlogin/{namespace}/revoke_notification_failed` when delivery and storage both fail.
- Extensions and revokes for the same grant run one at a time. If they overlap, the customer can retry after the first request finishes.
- Concurrent queue updates preserve other grants. Cron checks each notification again before sending it.
- A successful extension clears the old revoke for that grant. Queued revokes wait for HTTPS when required, and multiple Clients sharing a namespace process each retry event once.
- `Client::is_available()` returns false for invalid configurations.
- On PHP 8.4 and newer, the Client no longer writes two deprecation notices to the log.
- On multisite, cleanup and uninstall preserve ordinary memberships on sites where the user has no support grant.
- On multisite, access can be granted again after a site administrator removed the support user on the Users screen.
- When an access extension cannot be saved at TrustedLogin, the support user is removed the same way a revoke removes them, a revoke for TrustedLogin is queued, and `trustedlogin/{namespace}/access/revoked` fires.

#### 💻 Developer Updates

- To turn on agent access, set `agent/enabled` to `true` and name the AI service that reads the results in `agent/ai_provider`. Without that name the customer gets no agent option. `agent/actors` says who may use the access. Register your actions on `trustedlogin/{namespace}/agent/register_operations`. The [guide to agent access](docs/agent-access.md) has an example, the rules for what an action may return, how large your actions can be together, and every setting and filter.
- New `TrustedLogin\Agent\OperationCheck` class for your own tests. It runs an agent action and reports the result an agent would get, why there is none, and each table, option and file that your code changed.
- `Client::uninstall()` also ends agent access and removes its tables. The report has a new `agent_tables` count.
- Use `Client::is_available( $config )` to hide your own Grant Access links. When plugins share a PHP namespace, check that the method is callable first. See the example in the README.
- Both `Client::revoke_access()` and the one-argument `access/revoke` action work inside cron jobs. SDK timers pass a second argument to distinguish expiry from explicit revocation. Return true from `trustedlogin/{namespace}/defer_revoke` to defer the first notification to WP-Cron.
- `SupportUser::delete()` and `Client::revoke_access( 'all' )` return a `support_user_not_deleted` error when a support user is still on the site.
- The `support_users` count in the `Client::uninstall()` report includes only support users who were removed from the site.

## 1.12.0 (December 16, 2026)

Support agents now see a customer's WordPress admin in their own language when the site has it. The Grant Access popup now works for logged-in admins on sites that hide the login page, and on sites that install WordPress in its own folder. A support agent whose login fails because access expired goes back to your site to see why. Plugins that change every user list, for example to sort users by last login, no longer make a site member look like a support user. Granting support access now requires WordPress 4.5 or newer on the customer's site.

#### 🚀 Added

- Support agents see a customer's WordPress admin in their own language, when the customer's site has it (requires WordPress 4.7 or newer on the customer's site and TrustedLogin Connector 2.2.0 or newer on yours). English is always available.
- A `support_user/locale` setting for the language to use when an agent's language isn't available on the customer's site or your Connector doesn't send one. Without it, agents see the site's language.

#### 🐛 Fixed

- After a customer granted access from a support link, the page showed the WordPress login form instead of the access key.
- When a support login failed, the support agent landed on the customer's login form instead of back on your site, so they never saw why it failed.
- The page shown when a site refuses a support login showed its heading only in the browser tab.
- On sites that hide the login page with WPS Hide Login or with All In One WP Security's "Rename login page" setting, the Grant Access popup showed "Page not found". Admins who are already logged in to their site now go to the Grant Access screen on the site's own login page. Admins who aren't logged in must log in to their site first; until then the popup still shows "Page not found", so the hidden login address stays hidden. This only works when the popup is opened from your website (the `vendor/website` setting).
- On sites where WordPress is installed in its own folder, logging in from the Grant Access popup led to a broken address with the folder name twice (for example `/wp/wp/wp-login.php`).
- On sites with a plugin that changes every user list (for example, to sort users by last login), the Grant Access screen showed an ordinary site member as having support access, with a Revoke Access button that did nothing.
- On sites with such a plugin, admins can grant support access, it is removed on time when it expires, the content support users created goes to an admin, and only support users are ever removed.
- When a plugin set `role` to `administrator` and `clone_role` to `false`, content the support user created was left without an author when access ended. It goes to another admin.
- On those multisite networks, uninstalling could delete users who belonged to no site even though they were not support users.
- On sites with such a plugin, when expired support access was removed while access was being granted again, the new support user could lose its role.
- When logging was on and the log folder couldn't be written to, pages ran out of memory and didn't load.

#### 💻 Developer Updates

- New `trustedlogin/{namespace}/login_screen/redirect_url` filter. Return an empty string to turn off the redirect from a hidden `wp-login.php` to the site's login page. A returned URL that isn't on an allowed redirect host also turns it off.
- New `trustedlogin/{namespace}/support_user/locale` filter for the language an agent sees. It runs at each login and receives the chosen locale, the `Config` object and the locale the agent's site sent. Return an empty string to use the site's language.
- New `SupportUser::get_ids()` method. It returns the IDs of a namespace's support users, also when other plugins change user queries.
- Granting, extending and using support access requires WordPress 4.5 or newer. On older versions, the Grant Access screen asks the admin to update WordPress, and `Client::grant_access()` returns an `unsupported_wordpress` error.
- Removing support access works on WordPress 4.1 or newer: when it expires, when it is revoked and when your plugin calls `Client::uninstall()`.
- New `Client::is_wp_supported()` method and `Client::MINIMUM_WP_VERSION` constant. Use them to hide your own Grant Access links on sites that need to update WordPress first.

## 1.11.0 (September 24, 2026)

Support access now ends on time even if your plugin is inactive at expiry; a new `Client::uninstall()` removes TrustedLogin access and options when your plugin is deleted. This release restores fields sent to webhooks defined in the TrustedLogin dashboard, and adds additional safeguards to ensure each plugin's support users are separate on sites running more than one TrustedLogin integration.

#### 🚀 Added

- Expired support access is removed at the next hourly WordPress scheduled-task run, even if your plugin was inactive when it ran out (for example during a plugin update).
- `Client::uninstall()`, to be used inside your plugin's `uninstall.php`. It removes the support users, role, login endpoint, settings, scheduled events and log files the SDK stored for your plugin, and leaves other plugins' data alone. Pass your Config (with its API key) to also revoke the removed access in your TrustedLogin dashboard. [Learn how to set it up](https://docs.trustedlogin.com/Client/uninstall#add-the-call-to-uninstallphp).

#### 🛠 Changed

- The "Secured by TrustedLogin" badge on the Grant Access screen links to a short explainer of what TrustedLogin is, for customers who haven't heard of it.
- The debug panel on the Grant Access screen shows the webhook's domain and whether the URL comes from your config or your TrustedLogin dashboard. The full URL stays hidden.
- On multisite, revoking a support user removes them from the current site only. They are deleted from the network once they belong to no other site, so their content on other sites is kept.

#### 🐛 Fixed

- The Grant Access screen shows the support message field and the debug data consent checkbox again when your webhook URL is set in the TrustedLogin dashboard.
- Webhooks set in the TrustedLogin dashboard are sent for every grant, including the first grant on a site.
- On multisite, removing the last support user on one site no longer ends access for support users on other sites.
- On sites running more than one plugin that uses TrustedLogin, each plugin sees only its own support users.
- A grant that fails partway through no longer leaves an unused support user behind.
- The Grant Access error message lines up with the rest of the screen, reads as one complete sentence, and can be translated.

#### 💻 Developer Updates

- New `Client::uninstall( $config_or_namespace, $args )` static method. See the [Client uninstall guide](https://docs.trustedlogin.com/Client/uninstall) for the arguments, [return value](https://docs.trustedlogin.com/Client/uninstall#return-value) and [multisite options](https://docs.trustedlogin.com/Client/uninstall#multisite).
- `SupportUser::delete()` no longer removes the cloned support role if any other user on the site still has the role. It keeps the login endpoint while any support user remains on the network, and logs when it keeps either.
- The `trustedlogin/{namespace}/access/created`, `/extended`, `/revoked` and `/logged_in` webhook listeners are registered whether or not a webhook URL is known yet.
- New public helpers: `Remote::get_webhook_url()`, `Remote::get_config_webhook_url()` and `Remote::get_cached_webhook_url()` return the effective, Config and dashboard webhook URLs.

## 1.10.1 (May 12, 2026)

A small patch release. The customer-facing change is a fix for a fatal error on PHP 7.4 sites when viewing the SDK's debug-log admin page.

#### 🛠 Fixed

- Fix `Call to undefined function str_starts_with()` fatal on PHP 7.4 when the SDK debug log admin page builds its log download URL. `str_starts_with()` is a PHP 8.0 function; replaced with the 7.4-compatible equivalent.

#### 🚀 Added

- New `trustedlogin/{namespace}/in_local_development` filter for advanced testing scenarios where the SDK's lockdown / brute-force checks need to fire even though `WP_ENVIRONMENT_TYPE` reports `local` or `development`. Documented in the [Client hooks reference](https://docs.trustedlogin.com/Client/hooks) under "Advanced Internal Use Only".

## 1.10.0 (May 7, 2026)

When a support agent's access link doesn't work — expired, revoked, or blocked — they now see a clear explanation of what happened, and you see the failed attempt logged in the Connector plugin on your site. Previously, agents landed on the customer's login page without any signal why login failed.

You can now register the webhook URL in your TrustedLogin dashboard and have customer sites pick it up automatically, without needing to update the configuration code. Plus a security hardening pass on webhook delivery, a new reachability check on the Grant Access screen, and several capability and multisite fixes.

#### 🚀 Added

- Failed support logins now post back to the TrustedLogin service so you get a record of failed logins.
- A standalone "Support login could not complete" page that renders on the customer site when the round-trip can't complete — for example, the support service is unreachable, or the redirect target isn't a URL you've allowlisted. Includes a "Go back" link that safely returns the agent to the surface they came from.
- A reachability check on the Grant Access screen — when the customer site can't reach your support site (firewall intercept, misconfigured installation, network failure), the grant button is replaced with a clear error banner, a "Contact support" button, and a "Try reconnecting" link.
- Friendlier feedback after the redirect: agents who hit an expired, revoked, or blocked access key now see an explanation instead of a silent no-op landing page. A success banner appears in wp-admin on a successful grant, and an info notice (with display name) shows when an already-signed-in user hits their own access link.
- Adds support for the new **Gravity Forms field integration in Connector 1.5.0**: the grant popup now posts `grant`/`extend`/`revoke` events back to its opener along with the support user's expiration date, so the field can update its displayed access status in real time without polling.
- Customer sites can now pull the webhook URL from your TrustedLogin dashboard automatically — update it in the dashboard and customer sites use the new value on the next event, with no plugin update required.
- Per-namespace audit-log opt-out so vendors managing multiple TrustedLogin integrations on the same site can disable the audit log for one without affecting the others. See the [Client hooks reference](https://docs.trustedlogin.com/Client/hooks) for the constant name.
- New optional `vendor/public_key_fingerprint` Config setting that lets you pin your encryption key, defending against substitution attacks if a customer site is tricked into talking to a different host.
- New filter `trustedlogin/{namespace}/login_feedback/allowed_referer_urls` so support tools that span multiple domains (marketing site, help portal, white-label domains) can be added to the allowlist for the post-redirect "Go back" link. See the [Client hooks reference](https://docs.trustedlogin.com/Client/hooks).
- New filter `trustedlogin/{namespace}/webhook/request_args`, giving you full control over headers and body shape sent to the webhook URL.

#### 🛠 Changed

- Customer-facing error messages on the Grant Access screen have all been rewritten to drop internal product names and tell the customer what to do next instead.
- The `caps/add` and `caps/remove` settings now accept both list (`['edit_posts']`) and associative (`['edit_posts' => 'reason']`) array shapes. Previously the list shape silently failed to add or remove the configured capability.
- The support role is now reconciled against the current `caps` configuration on each grant. Previously, once the role had been created, subsequent changes to `caps/add` or `caps/remove` were ignored until the role was deleted.
- Creating a second support user with the same `vendor/email` now returns `WP_Error('email_exists')` unless the email contains the `{hash}` placeholder. Prevents accidental session-rebind on email collision.
- `Client::revoke_access()` returns `true` once the local cleanup completes, regardless of whether the support-side sync succeeded. Failed syncs are automatically retried with backoff so the support-side record eventually drops without blocking the admin's revoke action on transient errors.
- On WordPress multisite, deleting a support user now removes them from the network user table as well as per-site usermeta. Previously the per-site delete ran but the network-level cleanup didn't, leaving an orphan record that collided with subsequent grants on the same email.
- The grant button on the Grant Access screen now renders as a real `<button>` element so the browser's native `disabled` attribute prevents a rapid double-click from minting two support users.
- Transient rows are no longer autoloaded by WordPress, so Client SDK transients no longer pay the cost of being loaded on every page request.
- Webhook URLs are now treated as bearer secrets — validated on input, redacted to host-only in logs, and scrubbed from debug response dumps. Outbound delivery is hardened against internal-network targets.
- The `webhook/url` Config key (and its legacy `webhook_url` alias) still work but emit a one-time-per-request deprecation log; the dashboard-registered URL takes precedence when both are set.

#### 🐛 Fixed

- Fixes webhook POST requests being blocked by security plugins (Wordfence, Cloudflare, Imunify360, Sucuri) as false-positive XSS. The webhook body is now sent as JSON by default, avoiding the pattern that tripped those rules. If your custom receiver needs form encoding, you can revert via the `webhook/request_args` filter.
- Adding or removing capabilities with `caps/add` and `caps/remove` would fail if the capability arrays weren't associative with the capability as the key.
- A site running two TrustedLogin-enabled plugins now correctly isolates each plugin's namespace. Previously, the second plugin's namespaced filters, hooks, options, menus, and role could collide with the first.
- Tightens scoping of the lockdown counter to prevent a denial-of-service vector.
- Fixes `Client::revoke_access( 'all' )` not returning `true` after a successful revoke loop.
- Fixes a rare hang during support-user creation under specific username conditions.
- Tightens per-user scoping of the revoke nonce.

#### 🔒 Security

- Hardens the post-redirect "Go back" link against phishing.
- Tightens vendor public-key validation before caching.
- Sensitive headers are now scrubbed from debug log output.
- Log filenames are now derived with a per-site random salt.

#### 💻 Developer Updates

- New helper `Remote::redact_url()` returns the host portion of a URL (or `[invalid-url]` on parse failure) — useful if you want to surface a webhook URL in admin notices or logs without leaking the secret-bearing portion.
- Adds `Utils::delete_transient( $transient )` as the counterpart to `Utils::set_transient()`. Previously callers had to reach past the abstraction.
- Adds new error codes returned by `Remote::handle_response()`: `vendor_response_not_json` (firewall/CDN intercept detected), `missing_public_key` (your installation isn't fully configured yet), and `unexpected_response_code` (HTTP status preserved in the error data).
- Replaces the `bool $sanitize` parameter on `Utils::get_request_param()` with a `callable $sanitize_callback` (default: `'sanitize_text_field'`). The old `bool` signature is still honored for back-compatibility.
- `Remote::send()` gains an optional 5th `$timeout` argument (default `null` → existing 15-second behaviour, back-compat with all existing callers).
- Adds a proper `require` block to `composer.json` pinning PHP 5.3+ and `ext-curl`/`ext-json`. Previously the PHP floor lived in `require-dev` and was not enforced at install time.

## 1.9.0 (August 25, 2024)

- Added a minimum `vendor/namespace` length of five characters to help prevent collisions with other instances
- Fixed a flash of un-styled content on the Grant Access screens by outputting CSS earlier
- Addressed potential error when the `WP_Filesystem` class is not found
- Moved TrustedLogin images to inline CSS to simplify the build process
  - Removed need for `--relative_images_dir` flag in `build-sass` script
  - Removed `src/assets/loading.svg`
  - Removed `src/assets/lock.svg`
- Improved coding standards and documentation

## 1.8.0 (July 18, 2024)

- Implemented many speed enhancements
- Moved logging directory creation into own private method: `Logging::setup_logging_directory()` to clean up the `Logging::setup_klogger()` method
- Now compliant with WordPress PHPCS
- Use `gmdate()` instead of `date()` for log files and for users registration dates
- Moved `SecurityChecks::get_ip()` to `Utils::get_ip()`
- Added `Utils::get_user_agent()` to generate a user agent string with an optional max length
- Improved handling of potential errors
- Security enhancements
  - Escaped all error messages
  - Removed usage of `$_REQUEST` in favor of `$_POST` and `$_GET`
- Implemented PHPCS and PHPStan checks (thanks, [Daniel](https://code-atlantic.com))

## 1.7.0 (January 29, 2024)

- Added Utils class to handle common utility functions
- Converted usage of `get_site_transient()` and `set_site_transient()` to using `Utils::get_transient()` and `Utils::set_transient()`.
  - Scopes the storage to each blog instead of per-network, preventing potential issues with multisite
  - Fixes potential issues with object caching plugins that don't support transients, while allowing for auto-expiring data to be stored in the database
  - Prevents data from being "cleaned up" by site optimization plugins that remove expired transients

## 1.6.2 (January 26, 2024)

- Removed unnecessary request body when revoking site access
- Added index.php files to prevent directory listings
- Added check for a potential error when revoking support user

## 1.6.1 (September 22, 2023)

- Removed unnecessary payload when revoking site access
- Improved error logging:
  - Added error data to the logging, in addition to the code & message
  - Now returns the full API response when the response body is invalid
  - Switched to just-in-time creation of logging directory and log file
  - Added "Learn more" link to the logging directory `index.html`
  - Renamed the log files to `client-{namespace}-{Y-m-d}-{hash}.log` to be easier to distinguish and less verbose
- Fixed AJAX status code not being properly set when encountering an error

## 1.6.0 (September 7, 2023)

- Added `clone_role` configuration setting to allow the support user to be created with an existing role, rather than a clone of a role
- Added a `trustedlogin_{ns}_support_role` capability to the cloned support user role in order to better identify that the role is created by TrustedLogin
- Added `terms_of_service/url` setting to allow linking to a custom terms of service page
  - If not defined, the Terms of Service text and link will not be shown
- Converted CSS generation to use SCSS mixins to allow easier overrides by themes and plugins
- Removed borders around the role descriptions in the Grant Access form
- Clarified the language surrounding user roles in the Grant Access form
- Moved the admin toolbar link to next to the "Howdy, {username}" menu
  - Relabeled the link from "Revoke TrustedLogin" to "Revoke Access"
- Improved user creation flow to prevent errors when creating a user with an existing email address
- Fixed error when using PHP in strict mode
- Fixed error creating the support user when the `vendor/website` configuration exceeded 100 characters in length

## 1.5.1 (2023-04-18)

- Fixed PHP error caused by HEREDOC template formatting in `Form.php`

## 1.5.0 (2023-04-13)

- Added the ability for users to create support tickets when granting access—to enable, set `webhook/create_ticket` to `true` in the configuration array
  - Added second parameter, `$ticket_data` to `Client::grant_access()` method
  - Added `ticket` to the webhook data, with the following keys:
	- `message` (string)
- Added `Config::get_settings()` public method to get all settings
- Added `Encryption::get_remote_encryption_key_url()` public method to get the final URL used to fetch the vendor public key
- Added `Logging::get_log_file_path()` public method to get the full path to the log file
- Filtered the `$_POST` request that generates access to allow only defined fields
- Created new `Form.php` file and `Form` class to handle form rendering
  - Moved form-related methods from `Admin` to `Form`
- Modified `auth.scss` to support new ticket fields, admin debugging rendering, and improve styling

## 1.4.0 (2023-03-01)

- Added ability to send debug data, generated using the WordPress Site Health report, via webhook
- Added `Client::get_debug_data()` private method
- Modified the `webhook_url` configuration setting to be an array. Now, `webhook` is an array of `url` and `debug_data` keys
  - Passing `webhook_url` is still supported for backwards compatibility
- The SDK will no longer load on sites that lack Sodium, which is bundled with PHP 7.2+ and WordPress 5.2+, and available as a [PECL extension](https://pecl.php.net/package/libsodium) for PHP 7.0 and 7.1
- Added a public `Encryption::meets_requirements()` method to check whether the site meets the requirements for encryption
- Removed all Composer package dependencies
  - Added our own logging class
- Fixed typo in `trustedlogin/{namespace}/license_key` filter name

## 1.3.7 (2022-11-08)

- Improved styling of the authorization form
- Fixed `php-scoper` support by setting the root namespace for `\WP_Error` and `\WP_User`
- Fixed the role message always showing "similar" to a role when it was the same role
- Fix docblock to prevent Strauss from namespacing it

## 1.3.6 (2022-10-13)

- Fixed hard-coded message about the support user being created "1 day ago"
- Added missing translation hints
- Updated npm dependencies

## 1.3.5 (2022-10-12)

- Fixed rescheduling cron hooks when support access is extended

## 1.3.4 (2022-10-11)

- Changed to use `hash()` instead of `wp_hash()` for log naming; `wp_hash()` can be overridden, which is potentially insecure
- Switched to naming logs using a `sha256` hash for additional security

## 1.3.3 (2022-10-02)

- Fixed logging an error when license key configuration was undefined

## 1.3.2 (2022-09-30)

- Added `trustedlogin/{ns}/vendor/public_key/website` filter to modify the website used to fetch public key (this can be helpful when running tests)
- Added `.tl-client-grant-button` and `.tl-client-revoke-button` CSS classes to the respective buttons in the Auth screen
- Changed logging levels from `notice` to `error` when fetching the Vendor public key fails

## 1.3.1 (2022-09-21)

- Fixed PHP 8.1 warning related to performing string actions on `null`

## 1.3 (2022-08-12)

- Changed Now display the reference ID by default in both the login screen and the Grant Access screen
- Added `trustedlogin/{ns}/template/auth/display_reference` filter to control whether the reference ID is shown in the access form
- Added error handling when `SiteAccess::get_access_key()` fails

## 1.2 (2022-01-25)

- Fixed WordPress Multisite support  ([#84](https://github.com/trustedlogin/client/issues/84))
  - Also run `wpmu_delete_user()` when deleting support users
  - Use `{get|update|delete}_site_option` instead of `{get|update|delete}_option`
  - Add blog ID to hashes for unique keys and email hashes for each blog on a network
- Fixed hashing an empty string when no license was supplied
- Removed unnecessary database call by only registering endpoint when there's a valid TrustedLogin login request ([#75](https://github.com/trustedlogin/client/issues/75))
- Revoke TrustedLogin now always points to the Dashboard
  - Removed second argument from the `SupportUser::get_revoke_url()` method (`$current_url`)
- Added namespace in passed webhook data (under the key `ns`) to allow for more complex webhook functionality ([#83](https://github.com/trustedlogin/client/issues/83))

## 1.1 (2021-12-13)

- Improved admin menu configuration
  - Enhanced logic around whether and how to add a TrustedLogin menu to the sidebar depending on the `menu/slug` setting:
    - If `null`, the a top-level menu will be added.
    - If `false`, a menu item will not be added.
    - If a string, the `menu/slug` setting will be used as the `$parent_slug` argument passed to the [`add_submenu_page()` function](https://developer.wordpress.org/reference/functions/add_submenu_page/)
  - Added `menu/icon_url` setting that is used as the `$icon_url` parameter in [`add_menu_page()` function](https://developer.wordpress.org/reference/functions/add_menu_page/)
- If granting access fails, the reference ID is now passed onto the support URL using the `?ref=` query parameter
- Removed third arguments for `trustedlogin/{ns}/template/auth` and `'trustedlogin/{ns}/template/auth/footer_links` filters, since the namespace is already known
- Improved WordPress backward-compatibility by removing usage of:
  - `wp_date()` (added in WordPress 5.3); used `DateTime` instead
  - `wp_clear_scheduled_hook()` (added in WP 4.9); used `wp_clear_scheduled_hook()` instead
- Fixed filter naming: `trustedlogin/{ns}/public_key` renamed to `trustedlogin/{ns}/vendor_public_key`

## 1.0.2 (2021-10-07)

- Added `SupportUser::is_active()` method to check whether the passed user exists and has an expiration time in the future
- Added `ref` to the to `trustedlogin/{namespace}/access/extended` hook `$data` argument
- Modified some `WP_Error` error codes to be more consistent

## 1.0.1 (2021-09-27)

- Fixed issue where non-support users may see the "Revoke TrustedLogin" admin bar link

## 1.0.0 (2021-09-22)

This is the initial production release of TrustedLogin! Thank you to everyone who has worked on the project, including [Hector Kolonas](https://github.com/inztinkt), [Josh Pollock](https://github.com/Shelob9), and [Shawn Hooper](https://github.com/shawnhooper).

In addition, a deep thanks to our security auditors: James Golovich with [Pritech](https://www.pritect.net) and Ryan Dewhurst with [WPScan](https://wpscan.com).
