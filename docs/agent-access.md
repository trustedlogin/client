# Agent access: let an AI agent run actions on a customer's site

Available from version 1.13.0 of the Client.

With agent access, a customer can allow your support team's AI agent, or a bot you run, to call a short list of actions that read data on their site. You say what your plugin has, and the SDK makes the actions. You can also write your own. The customer ticks the ones they allow. The agent gets the result of an action and nothing else: no login, no password, no access to the WordPress admin.

- [What you need](#what-you-need)
- [Turn it on](#turn-it-on)
- [What the customer sees](#what-the-customer-sees)
- [Describe your plugin](#describe-your-plugin)
- [Write an action](#write-an-action)
- [What the SDK enforces](#what-the-sdk-enforces)
- [What stays your job](#what-stays-your-job)
- [Test an action](#test-an-action)
- [When you change an action](#when-you-change-an-action)
- [Actions the SDK brings](#actions-the-sdk-brings)
- [Filters](#filters)
- [Remove the data](#remove-the-data)
- [Tell your customers](#tell-your-customers)

## What you need

| Where | What |
|---|---|
| Customer's site | PHP 7.2, WordPress 5.7, HTTPS on port 443 or 8080, and InnoDB database tables. On other sites support access works as before, without the agent. |
| Your website | TrustedLogin Connector 2.2.0 with agent access turned on for your team. Its README explains how staff and bots connect. |
| Your plugin | The settings below. |

Agent access is off until you turn it on. While it is off, no agent code is loaded.

## Turn it on

Add `agent` to the settings you give the Client:

```php
$config = new \ProBlockBuilder\TrustedLogin\Config( array(
	// Your other settings.
	'agent' => array(
		'enabled'     => true,
		'actors'      => 'any',
		'ai_provider' => array(
			'name'        => 'Example AI',
			'privacy_url' => 'https://ai.example.com/privacy',
		),
	),
) );
```

| Setting | Meaning |
|---|---|
| `agent/enabled` | Must be exactly `true`. Default: `false`. |
| `agent/ai_provider` | **Required.** The AI service that reads the results. The customer sees its name, and a link to `privacy_url`, before they allow anything. Without a `name`, the customer gets no agent option and the reason goes to the TrustedLogin log. |
| `agent/can_read` | What the agent can read of your plugin. See [Describe your plugin](#describe-your-plugin). |
| `agent/actors` | Who may use the access: `staff` (people on your team, with an agent), `bot` (a bot you registered on the Connector) or `any` (both). Default: `any`. The customer reads who it is. |

If your team works with more than one AI service, name the one your support process uses. When `actors` includes staff, the page also says that staff may read the results with an AI tool of their own.

## What the customer sees

The Grant Support Access page shows a tick box for the agent. It is never ticked for the customer. Below it is a list with one line for each action: its label, and **Details** with the description. Only two actions of the SDK start ticked: the versions of WordPress and the server, and the list of plugins and themes. The rest start unticked, in two groups:

- **Can include personal data** has what you described, and two actions of the SDK. One text for all of them says what is removed before a result leaves the site, and what can stay.
- **Written by** and your name has the actions you wrote. It says that TrustedLogin cannot check what they read.

Below your label, the customer reads the name in the database: the post type, or the first options. **Details** has the name of every field, with your text for it. You can't turn any of this off. The site's log keeps the same names.

- Access ends when support access ends, and after 72 hours at most. It cannot be extended. The customer can allow the agent again on the same page while support access is active.
- It pauses when the agent does nothing for the time the customer chose. The default is 24 hours. The time counts from the agent's first action, so access does not pause while the ticket waits for an answer. Only the customer can resume it.
- When a bot may use the access, the page shows an **agent code** below the access key, such as `R5THD-2423A`. A bot can't start on the site without it, because the access key alone doesn't show that the request comes from your customer. The customer sends you both. New agent access has a new code. Your staff don't need the code. It is not in the webhook and not in the message of the grant popup, so ask the customer for it.
- The customer can pause or end it at any time, and reads every call in a log on the same page. The log is kept for 90 days after access ends. Of a request longer than 2 KB it keeps the start and a checksum.
- The administrator who allowed the agent gets an email when its access ends.
- A support login can pause or end agent access, but never allow it. Only the customer does that.

The option is hidden while your website publishes no signing key for agents. The Connector publishes one when agent access is on. The site asks again after two minutes, or after ten when it found a key.

## Describe your plugin

Most support questions need the same things: the settings of one form, a few options, and the code that somebody added. Say where your plugin keeps them, and the SDK makes the actions. Add `can_read` to the `agent` settings:

```php
'agent' => array(
	'enabled'     => true,
	'ai_provider' => array( 'name' => 'Example AI', 'privacy_url' => 'https://ai.example.com/privacy' ),
	'can_read'    => array(
		'templates'   => array(
			'post_type' => 'pbb_template',
			'fields'    => array( '_pbb_layout' => 'Layout', '_pbb_rules' => 'Rules' ),
		),
		'settings'    => array(
			'options' => array( 'pbb_version' => 'Version', 'pbb_settings' => array( 'columns' => 'Columns', 'cache' => 'Caching' ) ),
		),
		'custom-code' => array( 'prefix' => 'pbb' ),
	),
),
```

The customer sees a tick box for each:

> ☐ Read Block Templates (Details: "A list with titles, status and dates. Of each one also: Layout, Rules.")
>
> ☐ Read the settings of Pro Block Builder (Details: "These settings: Version, Columns, Caching. Of others that are stored with them, only the name.")
>
> ☐ List custom code that changes Pro Block Builder
>
> ☐ Read the custom code itself

- **The names on the left are yours to choose,** such as `templates`. The agent calls the action by it. The rules are the same as for [your own actions](#write-an-action).
- **What an entry has says what it is:** `post_type` for objects, `options` for settings, and `prefix` for custom code.
- **All start unticked,** because titles, texts and code can hold personal data. `sensitive` changes nothing.
- **To translate the texts, use a function.** `can_read` can be the name of a function that returns the list. It runs after `init`, when translations are loaded.
- **Every entry can have** a `label`, a `description` and a `warning` of its own, and `plugin`, the name of your plugin in the default texts. A `warning` is shown in addition to the page's own. It is your `vendor/title` when you leave it out.
- **A mistake is reported** with `_doing_it_wrong()`, also a misspelled name. Turn on `WP_DEBUG` while you write it.

### Start from a draft

This command looks at your plugin on a test site and writes a draft for you to shorten:

```
wp eval-file vendor/trustedlogin/client/bin/agent-draft.php pro-block-builder
```

`pro-block-builder` is the folder of your plugin. Use a site with a few templates and settings, because the draft names what it finds there. It holds names and no values.

A comment at the top lists what the draft leaves out:

- Names that look like a password or a key, such as `_pbb_api_key`.
- Names that look like personal data, such as `_billing_phone`. Email addresses and IP addresses are replaced when an agent reads a value, but names of people, phone numbers and street addresses are not.
- Fields that other plugins added to your post types.
- Tables of your own. Reading them needs [two functions](#objects).
- Custom code, when the only word your hooks start with is too short or too common.

Read the draft before you use it. Remove what support does not need, and write the texts as your customers know them. Check the keys of arrays too: a key can be the name of a customer.

### Objects

The agent can list the objects by title, with their status and dates, and read one with the fields you listed.

| Argument | Meaning |
|---|---|
| `post_type` | The post type of the objects. |
| `fields` | **Required.** What the agent gets of an object: meta keys, and `post_content`, `post_excerpt`, `post_name`, `post_parent` or `menu_order`. |
| `list` and `read` | In place of `post_type`, when the objects are not posts. `list` gets `( $search, $limit, $offset )` and returns arrays with `id`, `title`, `status`, `created` and `modified`. `read` gets `( $id )` and returns the values of `fields` by name, or `null`. The customer reads that a function of yours gives the values. |
| `label` | Default: the name of the post type. **Required** with `list` and `read`. |

### Settings

| Argument | Meaning |
|---|---|
| `options` | **Required.** Names of options. |
| `read` | When your settings are not options: a function that returns the values by name. |

### Which fields to list

**Only what is on the list leaves the site.** List what support asks customers for, and nothing that support does not need.

- **Give each a name that customers know:** `'_pbb_layout' => 'Layout'`. They read it next to `_pbb_layout`. The agent gets both. The description that the agent gets has the first 30 names. The customer can read all of them under **Details**.
- **To read a part of an array, or of JSON, name its keys:** `'pbb_settings' => array( 'columns' => 'Columns' )`. The agent gets the names of the other keys, without their values, so it knows what it can ask the customer about.
- **An option that holds many settings gives only their names** until you list the ones to read. A field of an object gives its whole value. A text of more than 4,000 characters is cut, and ends with `[...]`.
- **The SDK cleans the values, and it can miss something.** It replaces values with a name such as `api_key` or `password`, also in some other languages, and texts that look like a key, an email address or an IP address. A secret under a name like `field_7` that does not look like a key gets out. So do names of people, phone numbers and street addresses.
- **A longer list needs a new permission.** The list is part of the action, so the agent's calls are refused until the customer allows the agent again. You can change the texts at any time. See [When you change an action](#when-you-change-an-action).
- **A name that is a number can't have a text.** Write `array( '7' )`, and say in `description` what it is.

### Custom code

This is for problems that come from code somebody added to the site. It makes two actions. The first lists the code, and the second, `custom-code-source`, reads what is in that list.

| Argument | Meaning |
|---|---|
| `prefix` | **Required.** The word your names start with, with at least 3 characters. `pbb` looks for the hooks `pbb_` and `pbb/`, the CSS classes `.pbb-` and the theme folder `pbb`. Can be a list. Words that WordPress, PHP or themes use, such as `admin`, `init` or `function`, are refused. A prefix of several words, such as `wp_rocket`, needs one that is your own. |
| `hooks` | Other ways the names of your hooks start, such as `my-company/pbb/`. The agent sees which functions are on them, from where, and in which file and line. |
| `words` | Other words that show a snippet is about your plugin: a CSS class such as `.wp-block-pbb-`, or the name of a JavaScript object. |
| `templates` | Folders in a theme that replace your templates. |
| `skip_plugins` | Folders of your other plugins, such as `pbb-*`. Their functions are left out, like those of the plugin the SDK is in. |
| `code` | `false` leaves out the action that reads the code. Or a list with `label`, `description` and `warning` for it. It always starts unticked. |

Each hook, word and folder needs one of your prefixes in it, and hooks and words have at least 4 characters. When your plugin uses a second word, such as `ProBlockBuilder` in JavaScript, add it to `prefix`.

The Grant page counts what this finds on the customer's site: "Right now this matches 1 function, 0 templates, 0 snippets." It is counted in wp-admin, where other functions can be on your hooks than in the agent's call.

Where the agent can read code:

| Code in | In the list | Code |
|---|---|---|
| The theme and its parent, and must-use plugins | Yes | Only the function on your hook, or the template |
| WPCode, Code Snippets, Woody Code Snippets, FluentSnippets | Active snippets that name one of your hooks or words | The whole snippet |
| Gravity Forms Code Chest | JavaScript and CSS of a form that names one of your words | All of it |
| **Appearance > Customize > Additional CSS** | When it names one of your words | All of it |
| Other plugins | Yes | No |

- **The agent can't name a file.** It reads what is in the list, by an ID.
- **Keys in the code are replaced,** as in `$token = [redacted];`. One in a variable with an unusual name can be missed. That is why reading code has a tick box of its own. Now and then something harmless is replaced too.
- **The default description of the list names your hooks, words and folders,** so the customer sees what is looked for. If you write your own, say it there.
- **Some functions are missing.** The agent's call is a REST request, so a function that is added only in wp-admin or on a page is not on a hook then. Snippets are found wherever they run, because the SDK looks at their text.
- **On a network, the code is not read,** and snippets of the whole network are not listed. FluentSnippets keeps the snippets of all sites in one folder, so none of them are listed there.
- **A template folder that is a link is read only when it leads to a place in the theme.**

## Write an action

Write your own action for what a description can't say, such as why an entry is missing from a list. Register actions on the `trustedlogin/{namespace}/agent/register_operations` hook. The code calls an action an "operation".

```php
add_action( 'trustedlogin/pro-block-builder/agent/register_operations', function ( $registrar ) {
	$registrar->add( 'get-template', array(
		'label'         => __( 'Read a block template', 'pro-block-builder' ),
		'description'   => __( 'The title, status and date of one template. Not its content.', 'pro-block-builder' ),
		'input_schema'  => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => 'ID of the template.',
				),
			),
			'required'             => array( 'id' ),
		),
		'output_schema' => array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'properties'           => array(
				'found'    => array( 'type' => 'boolean' ),
				'title'    => array( 'type' => 'string' ),
				'status'   => array( 'type' => 'string' ),
				'modified' => array( 'type' => 'string' ),
			),
		),
		'permission'    => '__return_true',
		'execute'       => function ( $grant, $input ) {
			$template = get_post( $input['id'] );

			if ( ! $template || 'pbb_template' !== $template->post_type ) {
				return array( 'found' => false );
			}

			return array(
				'found'    => true,
				'title'    => $template->post_title,
				'status'   => $template->post_status,
				'modified' => $template->post_modified_gmt,
			);
		},
	) );
} );
```

| Argument | Meaning |
|---|---|
| Name | 1 to 64 characters: `a` to `z`, `0` to `9` and `-`. At least one letter, and no hyphen first. `end`, `check` and names that start with `tl-` are taken. |
| `label` | **Required.** What the customer reads next to the tick box. |
| `description` | What the action returns, in words a customer understands. Say what it leaves out. The agent reads it too. |
| `input_schema` | JSON schema of the input. Leave it out when there is no input. |
| `output_schema` | **Required.** JSON schema of the result. See below. |
| `permission` | **Required.** Gets `( $grant, $input )`. Return `true`, or a `WP_Error` to refuse. |
| `execute` | **Required.** Gets `( $grant, $input )`. Return the result as an array, or a `WP_Error`. |
| `deadline_seconds` | A result that comes later than this is not sent. 1 to 15, default 10. It does not stop your code. |
| `max_output_bytes` | A larger result is not sent. Counts the result as JSON, where a letter such as `é` takes 6 bytes. Default 65536, at most 1000000. |
| `sensitive` | Changes nothing. Every action you write starts unticked. |
| `warning` | A text that stays visible below the label, such as "Orders hold names and addresses." |

An argument that is not in this table is refused.

Some things to know when you write one:

- **On a network, only its administrators see your action.** Your code can read the tables of every site, so the administrator of one site can't allow it. The same goes for entries of `can_read` with `list` and `read` or with `read`.
- **No user is logged in.** `current_user_can()` is always false. The customer's tick is the permission. Use `permission` for rules about the input, such as "only templates of this plugin".
- **An error says nothing to the agent.** After a `WP_Error` or an exception, the agent only learns that the result was withheld. The customer's log shows the error code. For something that can happen, such as a wrong ID, return a field like `found`.
- **The input has the types of your schema.** You get `5`, not `"5"`, and `false`, not `"false"`. Fields the schema does not name are removed, or refused when you set `additionalProperties` to `false`.
- **Don't name a class of the SDK as the type of `$registrar` or `$grant`.** Two of your plugins can each bring a copy of the SDK with its own PHP prefix, and either copy can run your action.
- **`$grant`** has `id()`, `reference()` (your ticket reference, when there is one), `expires_at()` and `actor()` (the type and ID of who calls).

### The output schema

The schema has to name everything that can leave the site, so the customer's tick covers it:

- Give every field a `type` and every array `items`.
- Set `additionalProperties` to `false` in every object.
- Don't use `anyOf`, `oneOf`, `allOf` or `patternProperties`.
- A field with `password`, `pwd`, `secret`, `token`, `apikey`, `privatekey` or `licensekey` in its name is refused. Capitals, hyphens and underscores make no difference. When the field holds no secret, say why, and the customer reads the reason:

```php
'license_key_status' => array(
	'type'                   => 'string',
	'x-tl-not-secret'        => true,
	'x-tl-not-secret-reason' => __( 'Says valid or expired. The key itself is not sent.', 'pro-block-builder' ),
),
```

### The size of your actions

TrustedLogin passes the list of allowed actions to your website in one sealed text of at most 16 KB. That leaves about 11,000 bytes for the name, `label`, `description` and `input_schema` of all the actions a customer ticks. The output schema and the warning do not count. When the ticked actions are larger, the page asks the customer to untick some before anything is sent. So keep descriptions short, and test the page with all your actions ticked.

When an update of your plugin makes the list too large, agent access ends the next time the customer extends support access. The page tells them.

### Mistakes in an action

An action that breaks a rule is not registered. WordPress reports it with `_doing_it_wrong()`, so turn on `WP_DEBUG` while you write one.

## What the SDK enforces

Before your code runs:

- The call is signed by your Connector, for this customer, this action and this moment. A copy of it does not work twice.
- The customer allowed this action, and it has not changed since.
- Access is active, and the support login it belongs to still exists.
- The call is within the limits: 60 calls a minute, two at the same time and 5,000 in all.
- The call is written to the customer's log. If that fails, your code does not run.

While your code runs:

| Your code | What happens |
|---|---|
| Writes to the database through WordPress | The write is not sent, and the agent gets no result. |
| Reads with `SELECT`, `SHOW`, `DESCRIBE` or `EXPLAIN` | Works. Statements that lock rows or write files are refused. |
| Sets or deletes a transient | Not saved in the database, and your code goes on. |
| Sends an HTTP request | Gets a `WP_Error` with the code `trustedlogin_agent_no_http`. |
| Sends mail with `wp_mail()` | Not sent. `wp_mail()` returns `false`. |
| Switches to another site of a network | Stops your code. The agent gets no result. |
| Prints text | Thrown away. |
| Adds a function to the `shutdown` action | The function runs with the same limits. What other plugins added before your code ran is left alone. |
| Ends the request with `exit`, `wp_die()` or `wp_send_json()` | The agent gets no result. |

Before the result leaves the site:

- It has to match your schema. A result with a field that the schema does not name is not sent.
- It is searched for the site's database password, WordPress's keys and salts, and other constants with a name that ends in `_KEY`, `_SECRET`, `_TOKEN`, `_SALT`, `_PASSWORD` or `_PASS`. Also as JSON, HTML, in an address, or in Base64 inside a longer text. If one is found, nothing is sent. Values of fewer than 8 characters, public keys, and a `_KEY` that is made of words are not searched for. Nor is a secret that was changed in another way, such as hexadecimal, so never return one.
- The guard has to be whole. If your code removed its filters, for example with `remove_all_filters( 'query' )`, nothing is sent.
- Access has to be active still. If the customer ended or paused it while your code ran, nothing is sent.

## What stays your job

The guard catches mistakes. It is not a sandbox, and your code can get around it. The SDK does not see these:

- **Writes that go around WordPress:** files, the object cache, your own `mysqli` or PDO connection, stored functions, network sockets, and functions you give to `register_shutdown_function()`. An action must only read.
- **Other secrets.** API keys, license keys, tokens and passwords that your plugin or another one stores in the database. Never return a settings array as it is. Pick the fields one by one.
- **Personal data.** Names, email addresses, orders and form entries. Leave them out when support does not need them. If an action must return them, say so in `description` and `warning`. The SDK does not clean the results of actions you wrote.
- **Text from visitors.** A form entry or a comment can hold instructions for an AI. The Connector marks all results as text that is not to be trusted, but the agent you connect has to respect that. Return an ID or a count when that is enough.
- **Words the customer understands.** They decide by your label and description.

Everything an action returns goes to your company and to the AI service you named.

Pause Mode on TrustedLogin.com stops new runs and new logins. It does not stop a run that has already called an action, or log out a person who is already on a customer's site. To stop an open run, end it on the Agents screen of the Connector.

## Test an action

`OperationCheck` runs an action the way an agent's call does: with no user logged in, with the same limits on your code and the same checks of the result. It needs no grant, no Connector and no signature. It compares the site before and after, and reports what your code changed.

```php
class Agent_Actions_Test extends WP_UnitTestCase {

	public function test_get_template() {
		$id = self::factory()->post->create( array(
			'post_type'    => 'pbb_template',
			'post_title'   => 'Header',
			'post_content' => 'CUSTOMER TEXT',
		) );

		$client = pro_block_builder_trustedlogin(); // However your plugin gives you its Client.
		$check  = new \ProBlockBuilder\TrustedLogin\Agent\OperationCheck( $client->agent() );
		$report = $check->run( 'get-template', array( 'id' => $id ) );

		$this->assertSame( '', $report['error'], $report['detail'] );
		$this->assertSame( array(), $report['changes'] );
		$this->assertSame( array(), $report['refused'] );
		$this->assertSame( 'Header', $report['result']['title'] );
		$this->assertStringNotContainsString( 'CUSTOMER TEXT', wp_json_encode( $report['result'] ) );
	}
}
```

| In the report | Meaning |
|---|---|
| `error` | Empty when the agent gets the result. Otherwise a code: `unknown_operation`, `invalid_input`, `permission:{code}`, `vendor:{code}` for your own `WP_Error`, `exception`, `invalid_output`, `withheld_secret`, `output_too_large`, `deadline`, `guard:sql`, `guard:switch_blog`, `guard:output` or `guard:removed`. |
| `detail` | What went wrong: the message of the exception with its file and line, the field that does not match the schema, or the reason the action was not registered. |
| `result` | Exactly what would leave the site. `null` when nothing would. |
| `refused` | What the guard stopped: `sql`, `switch_blog`, `output`, `http` or `mail`, and `removed` when your code took its filters away. HTTP and mail don't make a call fail, so look here. |
| `changes` | Each table, option, file and folder that is different afterwards, such as `table wp_posts`, `option pbb_settings` or `file /path/to/file`. Empty for a good action. |

Write a test for each action, and give it test data with a made-up API key, email address and customer name. Check that `result` holds none of them.

It compares every table with the site's prefix and the whole `wp-content` folder. To compare other folders, name them: `new OperationCheck( $client->agent(), array( $folder ) )`. Links to other folders are not followed.

- It does not see changes to the object cache, to other databases or to files in other folders.
- An action that calls `exit` ends the test run too.
- **Use a test site.** It reads every table, and on a busy site it reports changes that other visitors made.
- It does not need PHPUnit. You can also call it from a file you run with `wp eval-file`, and print the report.

## When you change an action

A customer allows an action as it is. The SDK stores a hash of its name and its input and output schemas. If one of them is different after an update of your plugin, the agent's calls to that action are refused with `operation_changed` until the customer allows the agent again.

For an action you wrote, and for one with `list` and `read` or with `read`, the version of your plugin is in the hash too. So each update of your plugin needs a new permission for those, also when you did not change them. Access lasts 72 hours at most, so a customer meets this only when an update falls in that time. What you only described, without functions, keeps working after an update. When the function is not in a plugin or theme with a version, the content of its file is used instead. Raise the version of your plugin with each release: the SDK can't see a change without it.

- Titles, descriptions and reasons in the schemas are not part of the hash, so you can translate and correct them.
- The label, the description and the warning of the action are not part of it either. The customer's log keeps the words they agreed to. If an action does something else than before, give it a new name.
- An action you remove answers `unknown_operation`.

## Actions the SDK brings

| Name | What it returns |
|---|---|
| `tl-environment` | WordPress, PHP and database versions, debug settings, PHP limits, HTTPS, permalinks, cache drop-ins and some PHP extensions. |
| `tl-plugins` | Plugins and themes with their versions, and known updates. On a network: only the plugins that run on this site. |
| `tl-site-health` | The report under **Tools > Site Health > Info**, as WordPress copies it: without private fields, also when another plugin marks one as public. It is cleaned like the PHP errors, because other plugins add to it. Starts unticked. Not on networks. |
| `tl-php-errors` | Recent PHP errors. Email and IP addresses, card numbers and keys that are named as one or look random are removed. Names, phone numbers and street addresses can stay. Starts unticked. Not on networks. |

`tl-site-health` has all of WordPress's own sections, except the sizes of folders and whether the site can reach wordpress.org. Two things decide whether the part of another plugin is in it:

- **When the plugin adds it.** The agent's call is a REST request, so a plugin that uses the `debug_information` filter only in wp-admin is missing. To have your own section in the report, add the filter on every request.
- **What the plugin does there.** What it writes to the database is not stored. When it fails, the agent gets WordPress's own sections and `plugin_failed` is `true`.

Mark keys and tokens in your own section as `private`. Then WordPress and the agent both leave them out.

To offer fewer of them:

```php
add_filter( 'trustedlogin/pro-block-builder/agent/builtin_operations', function ( $names ) {
	return array_diff( $names, array( 'tl-site-health', 'tl-php-errors' ) );
} );
```

## Filters

`{namespace}` is your `vendor/namespace` setting.

| Hook | What it changes |
|---|---|
| `trustedlogin/{namespace}/agent/can_read` | What agents can read of your plugin. An add-on can add its own entries to the list. |
| `trustedlogin/{namespace}/agent/register_operations` | Action. Register the actions you wrote here. |
| `trustedlogin/{namespace}/agent/builtin_operations` | Which actions of the SDK are offered. You can remove names, not add them. |
| `trustedlogin/{namespace}/agent/calls_per_minute` | Calls a minute for each customer. Default 60, at most 999. |
| `trustedlogin/{namespace}/agent/retention_days` | Days the log is kept after access ends. Default 90, which is also the least. |
| `trustedlogin/{namespace}/agent/grant_capability` | Capability needed to allow the agent. Default `manage_options`. A support login never has it. |
| `trustedlogin/{namespace}/vendor/signature_keys/endpoint` | REST route of the signing keys on your website. Default `/trustedlogin/v1/signature_keys`. |

`trustedlogin/{namespace}/agent/delivery` is for tests of request links on local sites. Request links don't work on live sites yet: a customer who opens one is told so, and nothing happens.

## Remove the data

`Client::uninstall()` ends agent access and removes the agent tables, together with everything else the Client stored. While another installed plugin of yours with the same namespace uses the tables, they stay.

Call it from your plugin's `uninstall.php`, with the same `Config` your plugin starts the Client with:

```php
// The settings your plugin gives to new Client( $config ).
$config = new \ProBlockBuilder\TrustedLogin\Config( $settings );

\ProBlockBuilder\TrustedLogin\Client::uninstall( $config );
```

Don't pass only the namespace. The API key in the `Config` is needed to tell TrustedLogin that access has ended. Without it, TrustedLogin keeps the details of the access until it expires, your team can still start a run, and every call then fails.

## Tell your customers

Agent access sends data from the customer's site to you and to an AI service. If your plugin is on WordPress.org, its readme has to say so. Copy the text in [external-services.md](external-services.md).
