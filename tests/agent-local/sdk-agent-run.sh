#!/usr/bin/env bash
# Runs the local agent checks against the tl-agent-e2e customer site.
# Usage: tests/agent-local/sdk-agent-run.sh [route|builtins|grant|regression|all]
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

case "$which" in
	route) run sdk-agent-route-test.php ;;
	builtins) run sdk-agent-builtins-test.php ;;
	grant) run sdk-agent-grant-test.php ;;
	regression) bash "$HERE/sdk-agent-regression.sh" || status=1 ;;
	all)
		run sdk-agent-builtins-test.php
		run sdk-agent-grant-test.php
		run sdk-agent-route-test.php
		bash "$HERE/sdk-agent-regression.sh" || status=1
		;;
esac
exit $status
