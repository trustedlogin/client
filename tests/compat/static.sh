#!/usr/bin/env bash
# Fails when src/ calls a WordPress function or method that the oldest supported WordPress doesn't have:
# 4.1 for the SDK, 5.7 for agent access.
# Usage: composer test:compat:static
set -euo pipefail

cd "$(dirname "$0")"
./fetch.sh 4.1 5.7

# PHPStan loads vendor/ when it runs from there, and with it the stubs of a current WordPress.
cp ../../vendor/phpstan/phpstan/phpstan.phar .cache/phpstan.phar
php .cache/phpstan.phar analyse -c phpstan.neon --no-progress --memory-limit=2048M
php .cache/phpstan.phar analyse -c phpstan-agent.neon --no-progress --memory-limit=2048M
