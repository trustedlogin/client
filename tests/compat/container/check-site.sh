#!/usr/bin/env bash
# Installs one WordPress version in this container and runs every check on it.
# Usage: check-site.sh <WordPress version>
set -uo pipefail

version="$1"
root="/var/www/html/$version"
url="http://localhost/$version"
database="wp${version//./}"
failures=0

echo "WordPress $version, PHP $(php -r 'echo PHP_VERSION;')"

cp -R "/cache/wordpress-$version" "$root"
mkdir "$root/wp-content/plugins/pro-block-builder"
cp /compat/vendor-plugin.php "$root/wp-content/plugins/pro-block-builder/pro-block-builder.php"
cp -R /sdk/src "$root/wp-content/plugins/pro-block-builder/src"
cat > "$root/wp-config.php" <<PHP
<?php
define( 'DB_NAME', '$database' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', 'root' );
define( 'DB_HOST', 'db' );
define( 'DB_CHARSET', 'utf8' );
define( 'DB_COLLATE', '' );
define( 'WP_SITEURL', '$url' );
define( 'WP_HOME', '$url' );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
define( 'DISABLE_WP_CRON', true );
\$table_prefix = 'wp_';
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP
mkdir -p "$root/wp-content/uploads"
chown -R www-data "$root/wp-content"

report() { # <label> <problem, or nothing>
	if [ -z "$2" ]; then
		echo "  ok      $1"
	else
		echo "  FAILED  $1: $2"
		failures=$((failures + 1))
	fi
}

run() { # <check>; prints its result
	php /compat/check.php "$root" "$1"
}

# Every check also fails on a PHP fatal error or an SQL error, whatever it printed.
logged_errors() {
	grep -E 'PHP (Fatal|Parse|Catchable)|WordPress database error' /tmp/php-errors.log 2>/dev/null | head -1 | cut -c1-220
	: > /tmp/php-errors.log
}

check() { # <label> <check>
	local result errors
	result="$(run "$2")"
	errors="$(logged_errors)"
	[ "$result" = ok ] && result=""
	report "$1" "${errors:-$result}"
}

page() { # <label> <visitor|admin> <path> [text it must have] [text it must not have]
	local body code errors problem="" cookie=""
	[ "$2" = admin ] && cookie="$admin_cookie"
	body="$(curl -sS -w '\n%{http_code}' -H "Cookie: $cookie" "$url/$3")"
	code="${body##*$'\n'}"
	errors="$(logged_errors)"
	if [ "$code" != 200 ]; then problem="HTTP $code"
	elif ! grep -q '</html>' <<< "$body"; then problem="the page is cut off"
	elif [ -n "${4:-}" ] && ! grep -q -- "$4" <<< "$body"; then problem="\"$4\" is missing"
	elif [ -n "${5:-}" ] && grep -q -- "$5" <<< "$body"; then problem="\"$5\" is there"
	fi
	report "$1 ($2)" "${errors:-$problem}"
}

agent_dashboard() { # <label> <text the status code or the redirect must have>
	local answer errors problem=""
	answer="$(curl -sS -o /dev/null -w '%{http_code} %{redirect_url}' -H "Cookie: $agent_cookie" "$url/wp-admin/index.php")"
	errors="$(logged_errors)"
	[[ "$answer" == *"$2"* ]] || problem="$answer"
	report "$1" "${errors:-$problem}"
}

php -r "\$db = new mysqli( 'db', 'root', 'root' ); \$db->query( 'CREATE DATABASE $database' ) || exit( 1 );"
: > /tmp/php-errors.log
chmod 666 /tmp/php-errors.log

installed="$(run install)"
if [ "$installed" != ok ]; then
	report "install" "${installed:-$(logged_errors)}"
	exit 1
fi
: > /tmp/php-errors.log

admin_cookie="$(run admin-cookie)"
grant_screen="wp-admin/admin.php?page=grant-pro-block-builder-access"
grant_link="wp-login.php?action=trustedlogin&ns=pro-block-builder"

if [ "$(run can-grant-access)" = yes ]; then
	shown='tl-client-grant-button'
	not_shown='update WordPress to version'
else
	shown='update WordPress to version'
	not_shown='tl-client-grant-button'
fi

page "front page" visitor ""
page "login page" visitor "wp-login.php"
page "dashboard" admin "wp-admin/index.php"
page "plugins" admin "wp-admin/plugins.php"
page "users" admin "wp-admin/users.php"
page "Grant Access screen" admin "$grant_screen" "$shown" "$not_shown"
page "Grant Access link" admin "$grant_link" "$shown" "$not_shown"
page "Grant Access link" visitor "$grant_link" 'id="loginform"'

check "no agent code" no-agent-code
check "URL parsing" parse-url
check "grant access" grant
check "extend access" extend
[ "$shown" = tl-client-grant-button ] && check "agent login" login

check "support user for the next checks" create-support-user
page "Grant Access screen with a grant" admin "$grant_screen" 'revoke-tl='
revoke_path="$(curl -sS -H "Cookie: $admin_cookie" "$url/$grant_screen" | grep -oE "$url/[^\"]*revoke-tl=[^\"]*" | head -1 | sed -e 's/&#038;/\&/g' -e 's/&amp;/\&/g' -e "s#^$url/##")"
curl -sS -o /dev/null -H "Cookie: $admin_cookie" "$url/$revoke_path"
check "revoke link" support-user-removed

agent_cookie="$(run agent-cookie)"
agent_dashboard "dashboard (agent)" 200
check "access expires for the next checks" expire-access
agent_dashboard "dashboard after access expired (agent)" "$url/wp-login.php"
check "the agent's account is removed" support-user-removed

check "scheduled removal" scheduled-removal
check "scheduled removal, with TrustedLogin turned off" scheduled-removal-turned-off
check "scheduled removal, with plugins that change user queries" scheduled-removal-changed-queries
check "expired access cleanup" expired-access-cleanup
check "support user lookup in 3 queries" lookup-queries
check "uninstall" uninstall
check "uninstall, with an older SupportUser loaded" uninstall-older-support-user
check "extend with a missing timer and an older Cron loaded" extend-older-cron
check "revoke, with an older Cron loaded" revoke-older-cron
check "log folder that can't be written" log-folder-missing

[ "$failures" -eq 0 ]
