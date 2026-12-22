#!/usr/bin/env bash
# Checks agent access in a browser and over HTTP on the tl-agent-e2e customer site.
# The other agent tests run with PHPUnit: tests/test-agent-*.php.
# Usage: tests/agent-local/sdk-agent-run.sh [regression|browser|all]
set -u
E2E="${TL_AGENT_E2E_DIR:-$HOME/Local/dev/tl-agent-e2e}"
HERE="$(cd "$(dirname "$0")" && pwd)"
IN_CONTAINER=/var/www/html/wp-content/plugins/acme-support/client/tests/agent-local
MU_KEYS="$E2E/customer/wp-content/mu-plugins/sdk-agent-test-keys.php"
which="${1:-all}"
status=0

regression() {
	bash "$HERE/sdk-agent-regression.sh" || status=1
}

browser() {
	# Service API calls are answered by the site's tl-local-saas-stub.php mu-plugin.
	[ -f "$E2E/customer/wp-content/mu-plugins/tl-local-saas-stub.php" ] || { echo "FAIL  tl-local-saas-stub.php is missing; refusing to run the support-login flow"; status=1; return; }
	grep -q "ai_provider" "$E2E/customer/wp-content/plugins/acme-support/acme-support.php" || { echo "FAIL  acme-support.php sets no agent/ai_provider, so the page offers no agent access. Add 'ai_provider' => array( 'name' => 'Example AI', 'privacy_url' => 'https://ai.example.com/privacy' )"; status=1; return; }
	cp "$HERE/sdk-agent-test-keys.php" "$MU_KEYS"
	trap 'rm -f "$MU_KEYS"' EXIT
	echo "=== sdk-agent-browser.mjs"
	setup="$( cd "$E2E" && docker compose run --rm -T cli-customer wp eval-file "$IN_CONTAINER/sdk-agent-browser-setup.php" 2>/dev/null | tail -1 )"
	link="$(php -r '$d=json_decode($argv[1],true); echo $d["legacy_url"];' "$setup")"
	since="$(php -r '$d=json_decode($argv[1],true); echo $d["since"];' "$setup")"
	[ -n "$link" ] || { echo "FAIL  browser setup: $setup"; exit 1; }
	node "$HERE/sdk-agent-browser.mjs" "$link" "$E2E/artifacts/grant-time" "$since" || status=1
	echo "=== sdk-agent-browser-verify.php"
	( cd "$E2E" && docker compose run --rm -T -e SDK_AGENT_SINCE="$since" cli-customer wp eval-file "$IN_CONTAINER/sdk-agent-browser-verify.php" ) 2>&1 | grep -v ' Container '
	[ "${PIPESTATUS[0]}" -eq 0 ] || status=1
}

case "$which" in
	regression) regression ;;
	browser) browser ;;
	all) regression; browser ;;
	*) echo "Usage: tests/agent-local/sdk-agent-run.sh [regression|browser|all]" >&2; exit 2 ;;
esac
exit $status
