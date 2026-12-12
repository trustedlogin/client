#!/usr/bin/env bash
# Runs the local agent checks against the tl-agent-e2e customer site.
# Usage: tests/agent-local/sdk-agent-run.sh [route|builtins|grant|support|checkin|envelope|limits|regression|browser|all]
set -u
E2E="${TL_AGENT_E2E_DIR:-$HOME/Local/dev/tl-agent-e2e}"
HERE="$(cd "$(dirname "$0")" && pwd)"
IN_CONTAINER=/var/www/html/wp-content/plugins/acme-support/client/tests/agent-local
MU="$E2E/customer/wp-content/mu-plugins/sdk-agent-test-ops.php"
MU_KEYS="$E2E/customer/wp-content/mu-plugins/sdk-agent-test-keys.php"
which="${1:-all}"
status=0

cp "$HERE/sdk-agent-test-ops.php" "$MU"
cp "$HERE/sdk-agent-test-keys.php" "$MU_KEYS"
trap 'rm -f "$MU" "$MU_KEYS"' EXIT

run() {
	echo "=== $1"
	( cd "$E2E" && docker compose run --rm -T cli-customer wp eval-file "$IN_CONTAINER/$1" ) 2>&1 | grep -v ' Container ' 
	local rc=${PIPESTATUS[0]}
	[ "$rc" -eq 0 ] || status=1
}

browser() {
	# Service API calls are answered by the site's tl-local-saas-stub.php mu-plugin.
	[ -f "$E2E/customer/wp-content/mu-plugins/tl-local-saas-stub.php" ] || { echo "FAIL  tl-local-saas-stub.php is missing; refusing to run the support-login flow"; status=1; return; }
	# Screenshots show the vendor's real operations, not the test-only ones.
	rm -f "$MU"
	echo "=== sdk-agent-browser.mjs"
	setup="$( cd "$E2E" && docker compose run --rm -T cli-customer wp eval-file "$IN_CONTAINER/sdk-agent-browser-setup.php" 2>/dev/null | tail -1 )"
	link="$(php -r '$d=json_decode($argv[1],true); echo $d["legacy_url"];' "$setup")"
	since="$(php -r '$d=json_decode($argv[1],true); echo $d["since"];' "$setup")"
	[ -n "$link" ] || { echo "FAIL  browser setup: $setup"; exit 1; }
	node "$HERE/sdk-agent-browser.mjs" "$link" "$E2E/artifacts/grant-time" "$since" || status=1
	echo "=== sdk-agent-browser-verify.php"
	( cd "$E2E" && docker compose run --rm -T -e SDK_AGENT_SINCE="$since" cli-customer wp eval-file "$IN_CONTAINER/sdk-agent-browser-verify.php" ) 2>&1 | grep -v ' Container '
	[ "${PIPESTATUS[0]}" -eq 0 ] || status=1
	cp "$HERE/sdk-agent-test-ops.php" "$MU"
}

case "$which" in
	route) run sdk-agent-route-test.php ;;
	builtins) run sdk-agent-builtins-test.php ;;
	grant) run sdk-agent-grant-test.php ;;
	support) run sdk-agent-support-test.php ;;
	checkin) run sdk-agent-checkin-test.php ;;
	envelope) run sdk-agent-envelope-test.php ;;
	limits) run sdk-agent-limits-test.php ;;
	regression) bash "$HERE/sdk-agent-regression.sh" || status=1 ;;
	browser) browser ;;
	all)
		run sdk-agent-builtins-test.php
		run sdk-agent-grant-test.php
		run sdk-agent-support-test.php
		run sdk-agent-checkin-test.php
		run sdk-agent-envelope-test.php
		run sdk-agent-limits-test.php
		run sdk-agent-route-test.php
		bash "$HERE/sdk-agent-regression.sh" || status=1
		browser
		;;
esac
exit $status
