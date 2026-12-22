#!/usr/bin/env bash
# Downloads what the checks need into tests/compat/.cache, once.
# Usage: fetch.sh <WordPress version>...
set -euo pipefail

cache="$(cd "$(dirname "$0")" && pwd)/.cache"
mkdir -p "$cache"

fetch() { # <url> <folder>
	local url="$1" folder="$2" download
	[ -d "$cache/$folder" ] && return
	download="$(mktemp -d "$cache/download.XXXXXX")"
	curl -fsSL --retry 3 "$url" | tar -xz -C "$download" --strip-components=1
	chmod 755 "$download"
	mv "$download" "$cache/$folder"
}

for version in "$@"; do
	fetch "https://wordpress.org/wordpress-$version.tar.gz" "wordpress-$version"
done

fetch https://github.com/paragonie/sodium_compat/archive/refs/tags/v1.21.1.tar.gz sodium_compat
fetch https://github.com/paragonie/random_compat/archive/refs/tags/v2.0.21.tar.gz random_compat
fetch https://github.com/trustedlogin/client/archive/refs/tags/v1.11.0.tar.gz client-1.11.0
