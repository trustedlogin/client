#!/usr/bin/env bash
# Runs the SDK on old WordPress versions with PHP 5.6, inside a plugin that doesn't catch its exceptions.
# Usage: composer test:compat [-- <WordPress version>...]
#
# The default versions are the oldest one access is removed on (4.1), the last one access can't be granted
# on (4.4), the oldest one it can (4.5, Client::MINIMUM_WP_VERSION), and the oldest one with agent access
# (5.7), which PHP 5.6 is too old for.
#
# SDK_SRC=/path/to/src runs another copy of src/.
set -euo pipefail

cd "$(dirname "$0")"
versions=( "$@" )
[ ${#versions[@]} -gt 0 ] || versions=( 4.1 4.4 4.5 5.7 )

./fetch.sh "${versions[@]}"

trap 'docker compose down --volumes >/dev/null 2>&1' EXIT
docker compose up --detach --build --wait --quiet-pull

status=0
for version in "${versions[@]}"; do
	docker compose exec -T web bash /compat/check-site.sh "$version" || status=1
done
exit $status
