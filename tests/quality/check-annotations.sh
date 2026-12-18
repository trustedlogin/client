#!/usr/bin/env bash
# Fails when a test uses @covers. The tag limits recorded coverage to the code it names,
# so every other line the test runs reads as untested.

set -euo pipefail

cd "$(dirname "$0")/../.."

TAGGED="$(grep -rl -E '^[[:space:]]*\*[[:space:]]*@covers' --include='*.php' tests || true)"

if [ -n "$TAGGED" ]; then
	echo "Replace @covers with @see in these tests:" >&2
	echo "$TAGGED" >&2
	exit 1
fi
