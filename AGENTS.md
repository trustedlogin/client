# AGENTS.md — TrustedLogin Client SDK

> Customer-side WordPress library. Integrated by plugin/theme authors to let end users grant time-limited support access. Pairs with the `trustedlogin-connector` vendor plugin and the TrustedLogin SaaS at `app.trustedlogin.com`.

**Namespace:** `TrustedLogin\` (PSR-4 → `src/`)
**PHP:** 5.3+ (with sodium_compat for older WordPress)
**WordPress:** 5.2+ (with sodium_compat: 4.5+ to grant access, 4.1+ to remove it)
**Full project context:** `.claude/CLAUDE.md`

## Branching (Git Flow)

This repo uses Git Flow. Two long-lived branches:

- `main` — released code only. Every commit on `main` corresponds to a tagged release (`v1.10.0`, `v1.9.0`, …). Never commit directly; never open feature PRs against it.
- `develop` — integration branch. All ongoing work merges here.

Short-lived branches:

- `feature/<issue>-<slug>` — new features. Branch from `develop`, PR back into `develop`.
- `fix/<slug>`, `chore/<slug>`, `refactor/<slug>`, `test/<slug>`, `docs/<slug>`, `build/<slug>` — non-feature work. Same flow: branch from `develop`, PR back into `develop`.
- `chore/release-<x.y.z>` — release prep (version bump, changelog finalization). Branch from `develop`, PR back into `develop`.
- `hotfix/<x.y.z>` — urgent fix against a released version. Branch from `main`, PR into `main`, tag, then merge back into `develop`.

**Releases go from `develop` to `main`:** once the release prep is merged, open a `develop` → `main` PR titled `Release v<x.y.z>`, merge it with a merge commit, tag `v<x.y.z>` on that commit, then fast-forward `develop` to match `main`. Fixes found while the release PR is open go into `develop`, which updates the PR. Everything on `develop` ships in the release, so merge work for a later version after the release.

**Practical rules:**

- Default PR target is `develop`. Targeting `main` is reserved for the `develop` release PR and `hotfix/*` only.
- After a release lands on `main` and is tagged, fast-forward-push `origin/main` → `origin/develop` (`git push origin origin/main:develop`) so the two branches converge.
- The `Tests` and `PHP CI Tests` workflows run on every push and PR.
- The `Test quality` workflow runs on PRs to `main` or `develop` that change `src/`. It writes changed-line coverage and a mutation score to the run's summary and never fails on a low number. `tests/AGENTS.md` has the commands that list the lines.
- The `E2E` browser tests take about 20 minutes, so they run only on PRs to `main` or `develop` that change the SDK (`src/`) or the browser tests and their setup; the `paths` list in `.github/workflows/e2e.yml` is the full list. They don't run after a merge. Every release PR runs them, because each release changes `VERSION` in `src/Client.php`. To run them on any other branch: `gh workflow run e2e.yml --ref <branch>`.

## Security Commit & Comment Hygiene

Git history, code comments, and PR descriptions are **public** — they ship in the plugin zip, land in `git log`, and get indexed by search engines. Treat them as attacker-readable.

When landing a security fix, the commit message, comments, and PR body must describe the **new shape** of the code — never the vulnerable shape that preceded it. Specifically:

- **Don't describe the pre-fix vulnerability.** No "previously allowed X", "the old code accepted Y", "scheme-loose check", "HTTP was mistakenly trusted". If a reader can reconstruct the bug from the commit alone, you've leaked it.
- **Don't name exploit chains.** No "MITM → inject granted message", "confused-deputy → key harvest", "CSRF bypasses nonce". These are stepping stones for anyone doing patch-diff analysis on released versions.
- **Don't quote attacker capability.** No "an attacker who controls the parent origin could…", "a compromised proxy could inject…". Attacker capability descriptions are exploit recipes.
- **Don't narrate pre-fix state in code comments either.** Comments ship with the code — a `// Previously we did X, which allowed Y` comment is a permanent exploit recipe for every future release.

**What to write instead:** factual description of what the code now does. Type: `refactor(...)` or `fix(...)` — not `security(...)`. Describe the current shape as if you were writing it from scratch.

Examples of the rewrite:

| Avoid | Prefer |
|---|---|
| `security(envelope): validate signature before decrypting — decryption was previously run on untrusted bytes.` | `refactor(envelope): signature verification runs before decryption. Envelopes without a valid signature are rejected.` |
| `security(endpoint): sanitize $_GET['identifier'] — was echoed raw into the login form.` | `fix(endpoint): identifier is sanitized with sanitize_text_field() before rendering.` |
| `security(role): add current_user_can() check — previously any logged-in user could revoke support access.` | `refactor(support-user): revoke flow requires the manage_options capability.` |
| `// OLD: trusted the client-supplied nonce without verification` | *(delete the comment; let the code speak for itself)* |
| `// Fixes CVE-YYYY-NNNN vulnerability from v1.2.x` | *(delete the comment; reference the CVE in private notes)* |
| `// Plan A always returns client_ip_redacted; presenter passes through.` | `// Upstream returns the redacted IP only; presenter passes through.` |
| `// Spec: docs/superpowers/specs/2026-04-27-foo.md` | *(delete; let the code stand)* |
| `// TODO(planB-followup): test-harness fix needed` | `// TODO: form posts from about:blank end up at wp-login.php; need a different submit path.` |
| `// When SaaS adds the admin-scoped IP, switch on $is_admin here.` | *(delete; if it's not feasible today, don't write speculative scaffolding into source)* |

**Technical detail for private audit notes.** When a fix is non-trivial and you need to record the reasoning, write it in `SECURITY.md` entries kept in a private repo, in internal audit notes, or in the CVE disclosure itself — never in the public commit or the source tree.

**Squash only for security fixes.** If a security commit was written with exploit detail and you catch it before push, use `git commit --fixup=amend:<sha>` with a sanitized message and autosquash before the branch goes up. For already-pushed public history, coordinate with the team before force-push — some forks may already be tracking.

### Why this matters for the client SDK specifically

The client SDK is vendored into every customer's plugin zip — often thousands of sites per integrator. When a security fix lands in `main` and a release tag follows, patch-diff attackers will compare the tagged release to the previous version. A descriptive commit message shortcuts their reconnaissance. Unpatched downstream sites become targets the moment the commit is public.

Sensitive areas in this codebase where hygiene matters most:

- `src/Encryption.php`, `src/Envelope.php` — sodium crypto, signature verification, key handling
- `src/Endpoint.php`, `src/Ajax.php` — request surface, nonce/capability checks
- `src/SiteAccess.php`, `src/Remote.php` — SaaS envelope exchange, auth tokens
- `src/SupportUser.php`, `src/SupportRole.php` — privilege boundary, capability grants
- `src/Form.php` — user-facing rendering, escaping

## WordPress scheduling and lifecycle facts this SDK depends on

Each of these was asserted wrongly here first, then checked in WordPress core.

- **Plugin updates do NOT fire deactivation hooks.** `Plugin_Upgrader::deactivate_plugin_before_upgrade()` calls `deactivate_plugins( $plugin, true )` — silent — and `deactivate_plugins()` only fires `deactivate_{$plugin}` when `! $silent`. Core's own comment says "Prevent deactivation hooks from running." Background cron updates skip deactivation entirely. So "an update would churn this" is not a reason to avoid `register_deactivation_hook`.
- **WP-Cron unschedules a single event before firing it, and never checks that anyone is listening.** In `wp-cron.php`, recurring events are rescheduled first, then single events are unscheduled, then `do_action_ref_array()` runs. An event whose handler is not registered — because the plugin is inactive — is consumed and gone. Anything relying on a one-shot event to enforce expiry needs a backstop that survives the plugin being off.
- **`wp_privacy_delete_old_export_files` is the only hourly event core schedules**, and `default-filters.php` re-creates it on every `init` guarded only by `wp_installing()`. Everything else core schedules is twicedaily or slower, and the two daily cleanup events are scheduled from `wp-admin/admin.php`, so they only exist once someone loads an admin page.

## Ending access when TrustedLogin is off

`new Client()` throws when a constant turns TrustedLogin off, when the site doesn't meet the encryption requirements and when the config isn't valid. With initialization enabled and a nonempty namespace, it adds the cleanup hooks before those checks. Code those hooks run must not need a `Client` or sodium:

- `Revoker` revokes access, and `Client::revoke_access()` calls it. It deletes the support user also when the secret ID can't be hashed.
- `Cron::log_out_expired_user()` runs on `determine_current_user`, on every request with a logged-in user. It reads user meta that WordPress has already loaded, so it adds no database query. Don't create a `SupportUser` there: `SupportRole` runs a filter that vendors hook, and a callback that asks for the current user starts the lookup again.

`SupportUser::login()` also ends the WordPress session at the expiration time, which works while the vendor's plugin is inactive. Extending access doesn't extend a session that has started.

## Finding support users

A support user is a user who holds this namespace's identifier meta, `tl_{ns}_id`. `src/SupportUserQuery.php` finds them for `SupportUser`, `Uninstaller` and `Cron`, and follows the rules below. `tests/test-supportuser-query-filters.php` tests them.

### Where the meta lives

- `tl_{ns}_id` and `tl_{ns}_site_hash` are network-wide. `SupportUser::setup()` writes them with `update_user_option( ..., true )`, which stores the plain key.
- `tl_{ns}_expires` and `tl_{ns}_created_by` are per site. `update_user_option()` without `true` stores them as `{blog_prefix}tl_{ns}_expires`.

### Reading the identifier

Read it with `get_user_option( $this->identifier_meta_key, $user_id )`, as every read in the SDK does. For a network-wide key it returns the plain value.

Don't switch one read to `get_user_meta()`. For anything the SDK stored, the two return the same value, and a mix lets two reads of the same user disagree. Change how a key is read only for a case stored data can reach: check every write of the key first, for example `git log -p -S'user_identifier_meta_key' -- src/`.

### Querying for support users

Every user query in the SDK goes through the private `SupportUserQuery::get_user_ids( $args )`, which returns IDs only. Two methods call it: `get_identifiers()` finds support users, and `get_user_id_with_role()` looks for users who hold the cloned role and picks the admin who gets a support user's content. Don't call `get_users()` or `new WP_User_Query( $args )` for them.

Plugins change every user query on `pre_get_users`, for example setting `meta_key` to sort users by last login. That replaces the identifier key, and the query then returns ordinary members as support users. `get_user_ids()` undoes those changes on its own query only:

1. It creates an empty `WP_User_Query` and adds a `pre_get_users` callback at `PHP_INT_MAX`. On WordPress 4.6 and older it adds it at every priority in use as well: there, a callback that runs a user query of its own ends the hook after its priority.
2. `prepare_query( $args )` runs every plugin's callback, then ours. When the query is our own object, ours replaces `query_vars` with a new array from `WP_User_Query::fill_query_vars( $args )` (WordPress 4.3 and older don't have it, so there the filled arguments are saved at `- PHP_INT_MAX`, before other callbacks), so an array another plugin shares between queries keeps its values.
3. It removes the callback, also when another plugin's callback throws, then runs `query()`. A query that fails is logged as a warning.

What follows from that:

- Other plugins' callbacks still run, on our query and on theirs, including when a lookup runs inside another plugin's `pre_get_users` callback.
- A query for IDs has the same SQL and user-query cache as the equivalent `get_users()` call.
- Changes made on `pre_user_query` (the SQL clauses) or `users_pre_query` (a short circuit) still apply, as they do for `get_users()`.
- A callback that another plugin adds at `PHP_INT_MAX` while `pre_get_users` is running runs after ours, so its changes still apply. Running ours again after it would run every other callback twice. `get_user_ids()` sets the returned column back to `ID`, and the identifier check below covers the rest.
- Use `'number' => 0` to get every user. WordPress 4.3 and older turn `'number' => -1` into an invalid SQL limit and find nobody.

These do not work here:

- **Raw SQL on `usermeta`.** It has to rebuild the per-site capabilities join and the cache that `get_users()` already has. Checking membership with `is_user_member_of_blog()` instead misses users of archived, spam and deleted sites: it returns false for those sites, while `get_users( array( 'blog_id' => $id ) )` still finds their users.
- **`remove_all_filters( 'pre_get_users' )`, then adding the callbacks back.** A lookup can run while WordPress is running that hook (inside another plugin's callback), and emptying the hook then skips the rest of its callbacks for the outer query. It also turns off every other plugin's callbacks during our query, and covers only the hooks it names.
- **Adding a `meta_query` next to the plugin's `meta_key`.** WordPress joins the two with AND, so a support user without the plugin's meta (one who has never logged in) drops out.

Because the SQL and the result can still change, check every user a query returns before acting on that user:

- `get_identifiers()` runs the query for support users, loads the users and their meta in two more queries, however many there are, and checks each identifier. `SupportUser`'s `exists()`, `get()`, `get_all()`, `get_ids()` and `get_expired_identifiers()` use its result and don't check again. The identifier is stored for the whole network, so on multisite it also checks that the user is a member of the current site, unless the lookup is for the network.
- `get_user_id_with_role()` checks the role. It reads `WP_User::$caps` because `WP_User::$roles` leaves out roles that aren't registered at that moment.
- `get()` returns only the user who holds the identifier it was asked for, and `delete()` removes whoever `get()` returns. Keep `'number' => 0`: with a limit, another user can take the support user's place in the result.
- `delete()` runs again only for a different user. When the same user comes back, the deletion failed and `delete()` returns a `support_user_not_deleted` error.

`Uninstaller` can run with an older `SupportUser`: two plugins from one vendor can share a PHP prefix, and PHP loads each class once. `SupportUser` loads with the active plugin's `Client`, and `Uninstaller` loads later from the plugin being deleted. So `Uninstaller` finds support users with `SupportUserQuery`, deletes them by ID and reads the secret ID from the user's own site hash. Use `method_exists()` for methods and `defined()` with the fully qualified name for class constants absent from 1.11.0, and don't rely on a change to an existing method. `SupportUserQuery` has the same limit from the release after 1.13.0. `composer test:compat` runs this with the 1.11.0 class.

A change to a lookup or to an identifier read needs a test that fails without it. Run the tests on multisite (the default) and on single site (see `tests/AGENTS.md`, Multisite test-environment quirks).

## Agent access

`src/Agent` needs **PHP 7.2 and WordPress 5.7**, so it may use newer PHP and WordPress features than the rest of the SDK. Its files load only when the site has both and the vendor set `agent/enabled` to `true`; `Client::agent_supported()` and the constructor of `Client` decide that. Keep every name in `src/Agent` out of code that runs on other sites. `Client::agent()` loads the module on request.

`src/AgentAccess.php` is the exception. It ends and removes agent access where the module doesn't run: in `Revoker`, `Uninstaller` and the hourly job, also after agent access or TrustedLogin was turned off. It checks `Client::agent_supported()` and then loads `Storage` to see whether the site has agent tables.

Two plugins of a vendor can each bring a copy of the SDK with the same namespace and another PHP prefix. **The newest copy with agent access on acts for all of them:** it prints the box and the list, makes the grants and answers the calls. Each copy adds itself to `$GLOBALS['trustedlogin_agent_copies']` in `Agent::init()`, and `AgentAccess::get_owner()` picks one.

- `Form`, `Admin`, `Ajax`, `SiteAccess` and `Client` ask `AgentAccess::get_owner()`. The object can be of a newer or an older copy, so don't rename or drop a method they call: `Agent::screen()`, `grant_capability()` and `on_envelope_refused()`, and `Screen::is_for_form()`, `can_view()`, `view_capability()`, `top_html()`, `popup_top_html()`, `standalone_html()`, `grant_option_html()` and `agent_code_html()`. Add parameters only with a default.
- A hook that makes, shows or answers something checks `Agent::is_owner()`. Ending access does not: every copy may end it.
- The envelope can be sent by a copy from before agent access, which adds the agent access of the newest copy through the `envelope/meta` filter and reads no answer about it. So the newest copy reads the answer itself, on `http_response`.
- The box has its own script (`Screen::SCRIPT`), because WordPress keeps the first `trustedlogin-{ns}` script and an older copy can register it.

Rules for the Grant Support Access page:

- **Only the customer allows access.** `Agent::map_meta_cap()` refuses the grant capability to every support login, of any vendor. Check that capability for anything that allows, resumes or widens access. A support login may pause and end.
- **Vendors print the page where they like.** Agent forms post to `admin-post.php` and go back to the page they came from. Use `Screen::page_url()` only for a link in an email or a redirect that has no such page.
- **"Allow AI agent access" leaves support access as it is.** It has an AJAX action of its own, `tl_{ns}_allow_agent`, which only the copy that acts for agents answers. The Grant action can reach an older copy, which extends support access. `Client::allow_agent()` never creates or extends a support login and never removes one when the request fails.
- **The customer never has agent access that the vendor did not get.** The service keeps a handle of at most 16 KB (`Agent::MAX_HANDLE_METADATA`), so a larger one is not sealed, and the box adds up the ticked actions before it sends anything. An envelope that goes out without the handle of an open grant ends that grant once the service has it, because it replaces the one with the handle.
- **A new refusal code, end reason or pause reason needs words** in `CallLog::reason_text()`, `Agent::end_reason_text()` or `CallLog::pause_reason_text()`. `tests/test-agent-log.php` fails for a refusal code without them.

Rules for `Route` and the statements it runs:

- **`ended` is final.** The vendor's site gives up a grant after it, so a call answers `ended` only when the grant's row says so. When the database cancels a statement or a row can't be read, the answer is `busy`.
- **A run checks in with TrustedLogin until it gets a 204, and then never again on that grant.** The events of kind `checkin` say which runs did. `login_not_confirmed` and `run_not_held` go to the vendor's site as they came: after the first it tries again, after the second it reads the envelope again.
- **Every refusal after the signature check goes through `Route::deny()`,** which writes it to the customer's call log. A refusal before the check writes nothing.
- **`last_activity_at` is 0 until the first charged call.** The inactivity limit does not count before that. The charge statement sets the time, and resuming a grant that was never used keeps the 0.
- **Lock only the row you change.** Two calls of one grant run at the same time. An `UPDATE` or `DELETE` that searches the admissions table, also in a subquery, locks rows of other calls, and MySQL then cancels one of the two. Find rows with a plain `SELECT` and change them by ID. MariaDB does not show the problem, so test on MySQL.
- **`check` runs nothing of the vendor and is no use of the grant.** It answers after the admission, so the Connector knows that the site takes the grant before it counts a run.
- **The key list can be newer than the SDK.** `Keys::parse()` skips what it does not know. A pinned key with an unknown status is refused with `keys_unavailable`, and its grant stays: `missing` would end it for good.
- **A new condition in one of the statements needs a line in `tests/test-agent-database.php`.** The test takes the statements from a real call and runs each again on a grant that must not pass.
- **PHP skips `finally` after `exit()` and fatal errors.** Cleanup of an operation belongs in `Guard::stop()`, which also runs at the end of the request. It puts the guard around functions that the operation added to `shutdown`.

Rules for what leaves the site. `ErrorLog` picks the lines of the error log, `LogCleaner` cleans them, and `Secrets` knows the values of the site:

- **The agent code leaves the site only in the sealed handle.** Keep it out of the call log, emails, the webhook, messages to the opener of the popup and results of actions. The page shows it to users who can grant agent access, so never to a support login.
- **A log that other sites can write to gives only errors that name a file of this site.** Only `debug.log` in the site's own content folder is read whole.
- **An error keeps its file and line number.** `LogCleaner` splits them off before it touches the text. An agent can't use an error without them.
- **A pattern that fails drops the error.** Call `LogCleaner::swap()`, never `preg_replace()` with a fallback to the text it got.
- **A pattern reads each character a fixed number of times.** A visitor can put a very long value in the log. Use possessive quantifiers and a lookbehind, and add the text that is hard for a new pattern to `slow_logs()` in `tests/test-agent-error-cleaning.php`.
- **Remove a value before it is decoded, and look again after.** Decoding `a%26b` makes a value look as if it ends at the `&`. `clean()` decodes one layer at a time.
- **A new kind of secret is a line in `private_lines()`** of the same test. Check `useful_lines()` too: a rule that is too wide removes class and file names.
- **Code goes through `LogCleaner::code()`, settings and objects through `field()`.** `CodeCleaner` reads code part by part, so it knows which variable, key or function a text belongs to. Don't replace that with patterns over the whole code: a pattern takes a quote that closes for one that opens, and then a key gets out or code disappears.
- **`SecretName` decides which names are of a credential.** A name that is only maybe one, such as `lock_key`, hides values that are more than words.
- **A new case of code is an entry in `tests/data-agent-code.txt`,** either with what is taken out or as it stays. After a change, also clean the code of some large plugins and read what changed. Text that is hard for a pattern goes in `slow_code()` in `tests/test-agent-code-cleaning.php`.
- **A vendor describes its plugin in `agent/can_read`.** `Description` says what each entry can have and refuses a name it does not know, so add a new argument there and in `docs/agent-access.md`. Each copy of the SDK adds its own entries through the filter `trustedlogin/{ns}/agent/can_read`, because only one copy acts for the namespace.
- **What a vendor lists is an `enum` in the output schema** (`Fields`, `Objects`, `CustomCode`). So it is in the hash, and a longer list needs the customer's permission again. Keep it so for anything new a vendor can widen. The texts for the customer are not in it.
- **The SDK decides what starts ticked and what the page warns of,** never the vendor (`Registry::validate()`, `Screen::operations_list()`). Whatever a vendor names stands next to its name in the database, on the page and in the `grant` event. Pass a new kind of name through `reads`.
- **What `CustomCode` looks for has the vendor's prefix in it.** `CustomCode::COMMON_WORDS` holds the words that are no prefix.
- **Code of the vendor is in the hash by its version** (`Implementation`). An operation of the SDK that calls a function of the vendor lists it in `vendor_code`. On a network, that also leaves it to the network's administrators.
- **A vendor's operation can have only the names in `Registry::ARGUMENTS`.** An older SDK has to refuse an operation that a newer one would treat differently, such as one that writes.
- **`Draft` prints names, never values,** and leaves out names that `SecretName` knows, names of personal data, and fields of other plugins. A vendor can paste the draft as it is. Try a change on a few large plugins: `wp eval-file bin/agent-draft.php {folder}`.
- **An agent reads code by an ID from the list, never by a file name.** `CustomCode::find()` runs again at each call, and code that it does not find can't be read.
- **`Snippets` reads where each snippet plugin stores its code, and calls none of their functions.** Check it against a new version of WPCode, Code Snippets, Woody Code Snippets, FluentSnippets or Gravity Forms Code Chest.
- **The hash of an operation leaves out text for people** (`Registry::TEXT_KEYWORDS`). The customer allows it in their own language, and calls are checked in the language of the site.

Rules for ending support access. `tests/test-agent-ending.php` has a test for each way it ends; add a new way there:

- **Agent access ends first,** before a lock or a request to TrustedLogin. Call `AgentAccess::end()` when the new code doesn't go through `Revoker`.
- **Hooks are not enough.** A support user can be deleted while the plugin isn't running. `Agent::check_support_login()` runs at each agent call and in the hourly job, and ends a grant whose support user is gone or has expired.
- **On a network, `remove_user_from_blog` is the hook that fires for every removal,** on the site that loses the user. `wpmu_delete_user` fires on the main site.
- **Check `Storage::installed()`, not `ready()`,** before ending a grant. `ready()` is false while the tables wait for an update.
- **A support user deleted outside `Revoker` is reported to TrustedLogin through the revoke queue.** Code that deletes one and tells TrustedLogin itself holds the grant's `RevokeLock`, so the notice isn't sent twice.

Plugins of one vendor can share the agent tables. Each copy of the SDK adds its file to the option `agent_copies`, at a grant and in the hourly job. Uninstalling one plugin keeps the tables while the file of another copy exists.

Vendors read two pages in `docs/`, which ship with the package. Keep them true:

- `docs/agent-access.md` lists each setting, hook, limit and rule for actions. A test runs its example action.
- `docs/external-services.md` is text that vendors copy to their readme on WordPress.org. It must name every request the SDK sends. `tests/test-agent-requests.php` fails when the SDK sends another request or another field.

`Agent\OperationCheck` is for vendors' tests. The SDK never calls it. It is in `src/` so it gets the vendor's PHP prefix and loads like the other classes.

The tests are `tests/test-agent-*.php`, in the integration suite and in the group `agent`:

```bash
vendor/bin/phpunit --group agent                                  # multisite
WP_MULTISITE=0 vendor/bin/phpunit --group agent                   # single site
vendor/bin/phpunit --filter TrustedLoginAgentRouteTest            # one class
composer lint:agent-compat                                        # PHP 7.2 syntax
```

They need `WP_TESTS_DIR` like the other integration tests (`tests/AGENTS.md`). Run both, because `tl-site-health` and `tl-php-errors` are offered only on a single site. `tests/AGENTS.md`, Agent tests, explains how to write one.

`tests/agent-local/sdk-agent-run.sh` drives the Grant Support Access page in a browser. It needs a local customer site in Docker whose test vendor sets `agent/ai_provider`, so CI does not run it.

## Testing traps

- **`update_user_option()` prefixes the meta key with the blog name unless you pass `$global = true`.** `SupportUser::setup()` passes it for the identifier and site-hash keys but not for `expires`/`created_by`. A fixture that seeds meta without the flag writes `wp_tl_{ns}_id` while the code queries `tl_{ns}_id`, so `get_all()` returns nothing and the test fails for a reason that has nothing to do with the code under test.
- **`SupportUser::get()` re-hashes any identifier longer than 32 characters.** `Encryption::hash()` emits exactly 32 (16 bytes hex), so a stored identifier passes through untouched — but a fixture seeded with `wp_generate_uuid4()` (36 chars) gets hashed again and never matches. Seed identifiers at 32 characters.
- **`phpstan` must run inside the wp-env container.** On a PHP 8.4 host it fatals inside its own phar (`ReflectionClassConstant::IS_PUBLIC` type incompatibility) — a tooling failure that reads like a code error. Use `wp-env run tests-cli --env-cwd=wp-content/plugins/client vendor/bin/phpstan analyse --memory-limit=2048M` (the `composer phpstan` limit). With the default 128M it crashes with "reached configured PHP memory limit".
- **On a PHP 8.4 host, `phpcs` aborts on `src/SupportUser.php`** with `An error occurred during processing; checking has been aborted. (Internal.Exception)`, so the file is not linted. Run it inside the wp-env container, where it lints the file: `wp-env run tests-cli --env-cwd=wp-content/plugins/client vendor/bin/phpcs`.

## Comment Discipline

Code comments, docblocks, and commit messages are **public artifacts**: standalone documentation of what the code does today, never a journal of how it got there.

Default to writing no comments. A well-named identifier and the code that follows it should carry the meaning. Add a comment only when the *why* is non-obvious to a future reader.

**Don't write meta-narrative.** Comments that explain the developer's reasoning — "Defense in depth:", "Belt-and-suspenders:", "Cheaper than the alternative because…", "We do this instead of X because Y" — are narrative *about* the code, not part of it. PR descriptions and commit messages are the right home for that voice. Comments that survive in source become stale signal that rots faster than the code does.

**Don't restate the obvious.** A comment immediately above `update_user_meta(...)` saying "Update the user meta" wastes everyone's time. If the call doesn't read clearly, fix the names — don't paper over with prose.

**Don't reference the audit, review, task, PR, or ticket that prompted the code.** No audit finding IDs ("fixes audit P3 #1", "see internal audit"), no CodeRabbit / Mockery / "review found" attributions, no "added for issue #66" / "per review feedback" / "this was the fix in PR #142", no JIRA / Linear / GitHub-issue numbers in code (`# fixes ABC-123` belongs in the PR description). Those handles rot the moment the PR is closed, and audit references give searchers a handle to pivot from — audit artifacts belong in private notes. The thing the comment cared about is in `git blame` and in the PR body — leave it there.

**Don't reference internal plans or specs.** No "Plan A / Plan B / Plan C" or other internal codenames, no "spec:" / "design doc:" / "see docs/superpowers/..." path pointers, no "TODO(<initiative>-followup)" tags — plain `TODO:` describing the gap is fine. The code is the source of truth; if a comment needs an off-tree document to make sense, the comment is wrong.

**Don't write speculation.** No "future SaaS revision will…" or "when X lands we'll switch on…". If you can't make the change today, file a ticket; don't seed a code comment that will rot into a stale promise.

**Don't narrate version-target trade-offs at the call site.** A comment like "we duplicate the cleanup here because the SDK targets PHP 5.3 (no `finally` until 5.5)" is meta narrative about *why the file looks this way*. A reader can see it looks that way; the *why* belongs in this file, not at every call site.

**Do keep comments** that describe a hidden constraint, a subtle invariant, a workaround for a specific bug, or a surprising behavior — things a reader would otherwise have to discover the hard way. These earn their place.

**What to write instead:** factual description of *what the code does now*, with the trigger that made it non-obvious. "We use generic message X here so an attacker can't distinguish failure modes" is good — it stands on its own. "Per Plan B's spec section, …" is bad — the reader has no way to verify or even find the spec. If the comment needs the reader to know about an internal artifact, write the documentation in the right place (the PR description, an internal `docs/`, the audit log) and let the code stand on its own. Rewrite examples: the Avoid/Prefer table in **Security Commit & Comment Hygiene** above.

### PHP version target

The SDK runtime supports **PHP 5.3+** (per `composer.json` and `.phpcs.xml.dist`'s `testVersion`). New code must run on 5.3 — no `\Throwable`, no `finally`, no `static function () {}`, no `??` null coalesce, no return-type hints, no arrow functions. Build/test environments are PHP 7.4+ (PHPStan `phpVersion: 70400`, PHPUnit on 8.2), but anything the SDK actually ships has to clear the 5.3 bar.

### WordPress version target

Two rules, so an old site is never broken and never keeps a support user it should have removed:

- **Granting, extending and using access requires WordPress 4.5** (`Client::MINIMUM_WP_VERSION`). On older versions `Client::grant_access()` returns `unsupported_wordpress` and the Grant Access screen asks the admin to update.
- **Removing access works on WordPress 4.1 and newer:** expiry, revoking and `Client::uninstall()`. This stays true for every 1.x release.

**Every call to a WordPress function or method newer than 4.1 needs a guard**, also in code that only runs on 4.5+. Put the fallback in `Utils` when more than one place needs it. Use `Utils::doing_ajax()`, `Utils::doing_cron()`, `Utils::parse_url()` and `Utils::get_url_part()` instead of `wp_doing_ajax()` (4.7), `wp_doing_cron()` (4.8), `wp_parse_url()` (4.4) and its component argument (4.7). Read the version with `Utils::get_wp_version()`, because plugins that hide the version overwrite the global.

Three checks run on every PR that changes the SDK (`.github/workflows/oldest-wordpress.yml`):

- `composer test:compat:static` runs PHPStan against the WordPress 4.1 source and fails on any unguarded newer function or method. It checks `src/Agent` against WordPress 5.7.
- `composer test:compat` runs the SDK on WordPress 4.1, 4.4, 4.5 and 5.7 with PHP 5.6 in Docker: every page loads, expiry, revoking and uninstalling remove the support user, and no agent code loads. Pass versions to run others: `composer test:compat -- 4.3`.
- The agent tests run on WordPress 5.7 with PHP 7.2.

**Raising the 4.5 minimum** can happen in a minor release, never in a patch. Change `MINIMUM_WP_VERSION`, `minimum_supported_wp_version` in `.phpcs.xml.dist`, the default versions in `tests/compat/run.sh`, the changelog, the README and the docs site together. Raising 4.1 or the PHP minimum needs a major release.
