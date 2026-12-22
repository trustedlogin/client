#!/usr/bin/env bash
# Installs what the agent tests need on PHP 7.2 and WordPress 5.7, the oldest versions with agent access.
# The other development tools need a newer PHP, and the test library of WordPress 5.7 needs PHPUnit 7.
#
# Changes composer.json and composer.lock, so run it in a copy of the repository.
set -euo pipefail

cd "$(dirname "$0")/../.."

composer remove --dev --no-update --no-interaction \
	dealerdirect/phpcodesniffer-composer-installer \
	phpcompatibility/phpcompatibility-wp \
	phpstan/extension-installer \
	phpstan/phpstan \
	scssphp/scssphp \
	symfony/filesystem \
	szepeviktor/phpstan-wordpress \
	wp-coding-standards/wpcs

# Composer refuses a version with a security advisory, and every PHPUnit 7 has one.
COMPOSER_NO_SECURITY_BLOCKING=1 composer require --dev --no-interaction --no-progress --with-all-dependencies phpunit/phpunit:^7.5
