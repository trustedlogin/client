#!/usr/bin/env bash
#
# Reports how well the tests guard the lines a branch changes in src/.
#
#   tests/quality/run.sh coverage [base]   Which changed lines no test runs.
#   tests/quality/run.sh mutation [base]   Which small breaks to the changed lines no test catches.
#   tests/quality/run.sh all [base]        Both, with one run of the tests.
#
# base is the branch the work merges into. Default: origin/develop.
# Requirements and the TL_* settings are in tests/AGENTS.md.

set -euo pipefail

INFECTION_VERSION='0.35.16'
INFECTION_SHA256='151ebb47ad0d5b74529c35cc774d370e33f94496e337ba05f7e166452fdaa649'

MODE="${1:-all}"
BASE="${2:-origin/develop}"
PHP="${TL_PHP:-php}"
INFECTION_PHP="${TL_INFECTION_PHP:-$PHP}"
CACHE_DIR='tests/quality/.cache'
COVERAGE_DIR="$CACHE_DIR/coverage"
MUTATION_LOG="$CACHE_DIR/mutation.json"

cd "$(dirname "$0")/../.."

case "$MODE" in
	coverage | mutation | all) ;;
	*)
		echo "Usage: tests/quality/run.sh <coverage|mutation|all> [base]" >&2
		exit 2
		;;
esac

if ! git rev-parse --verify --quiet "$BASE^{commit}" > /dev/null; then
	echo "$BASE is not a commit in this repository. Fetch it, or name another base." >&2
	exit 2
fi

FORK="$(git merge-base "$BASE" HEAD)"

if git diff --quiet "$FORK" -- src; then
	echo "No line of src/ differs from $BASE. Nothing to report."
	exit 0
fi

# A @covers tag limits recorded coverage to the code it names, so every other line the test runs reads as untested.
TAGGED="$(grep -l -E '^[[:space:]]*\*[[:space:]]*@covers' tests/test-*.php || true)"

if [ -n "$TAGGED" ]; then
	echo "Replace @covers with @see in these integration tests, then run this again:" >&2
	echo "$TAGGED" >&2
	exit 1
fi

if ! "$PHP" -r 'exit( extension_loaded( "xdebug" ) || extension_loaded( "pcov" ) ? 0 : 1 );'; then
	echo "$PHP has no coverage driver. Install Xdebug or PCOV, or point TL_PHP at a PHP that has one." >&2
	exit 1
fi

TOTALS_ONLY=()

if [ "${TL_TOTALS_ONLY:-0}" = '1' ]; then
	TOTALS_ONLY=(--totals-only)
fi

rm -rf "$COVERAGE_DIR" "$MUTATION_LOG"
mkdir -p "$COVERAGE_DIR"

# Each run names itself in TEST_TOKEN, which gives it its own database tables.
echo "Running the multisite suite with coverage."
TEST_TOKEN=m XDEBUG_MODE=coverage "$PHP" vendor/bin/phpunit \
	--coverage-filter src \
	--coverage-clover "$COVERAGE_DIR/multisite.xml" \
	--coverage-xml "$COVERAGE_DIR/coverage-xml" \
	--log-junit "$COVERAGE_DIR/junit.xml"

if [ "$MODE" != 'mutation' ]; then
	echo "Running the single-site suite with coverage."
	TEST_TOKEN=s WP_MULTISITE=0 XDEBUG_MODE=coverage "$PHP" vendor/bin/phpunit \
		--coverage-filter src \
		--coverage-clover "$COVERAGE_DIR/single-site.xml"

	echo "Running the unit suite with coverage."
	XDEBUG_MODE=coverage "$PHP" vendor/bin/phpunit \
		--configuration=phpunit-unit.xml \
		--coverage-filter src \
		--coverage-clover "$COVERAGE_DIR/unit.xml"

	"$PHP" tests/quality/changed-lines.php "$BASE" \
		"$COVERAGE_DIR/multisite.xml" "$COVERAGE_DIR/single-site.xml" "$COVERAGE_DIR/unit.xml" \
		${TOTALS_ONLY[@]+"${TOTALS_ONLY[@]}"}
fi

if [ "$MODE" = 'coverage' ]; then
	exit 0
fi

if ! "$INFECTION_PHP" -r 'exit( PHP_VERSION_ID >= 80300 ? 0 : 1 );'; then
	echo "Mutation testing needs PHP 8.3 or newer. Point TL_INFECTION_PHP at one." >&2
	exit 1
fi

INFECTION="${TL_INFECTION:-$CACHE_DIR/infection-$INFECTION_VERSION.phar}"

if [ ! -f "$INFECTION" ]; then
	echo "Downloading Infection $INFECTION_VERSION."
	curl -fsSL -o "$INFECTION.part" \
		"https://github.com/infection/infection/releases/download/$INFECTION_VERSION/infection.phar"

	if command -v sha256sum > /dev/null; then
		FOUND_SHA256="$(sha256sum "$INFECTION.part" | cut -d ' ' -f 1)"
	else
		FOUND_SHA256="$(shasum -a 256 "$INFECTION.part" | cut -d ' ' -f 1)"
	fi

	if [ "$FOUND_SHA256" != "$INFECTION_SHA256" ]; then
		rm -f "$INFECTION.part"
		echo "The Infection download does not match the pinned checksum." >&2
		exit 1
	fi

	mv "$INFECTION.part" "$INFECTION"
fi

# The reports below print the mutants, so Infection prints none and adds no annotations.
echo "Breaking the changed lines of src/, one at a time, and running the multisite tests that reach each line."
XDEBUG_MODE=off "$INFECTION_PHP" "$INFECTION" run \
	--coverage="$COVERAGE_DIR" \
	--skip-initial-tests \
	--git-diff-lines \
	--git-diff-base="$BASE" \
	--with-uncovered \
	--threads="${TL_THREADS:-max}" \
	--show-mutations=0 \
	--logger-github=false \
	--logger-json="$MUTATION_LOG" \
	--no-progress \
	--no-interaction

"$PHP" tests/quality/mutants.php "$MUTATION_LOG" ${TOTALS_ONLY[@]+"${TOTALS_ONLY[@]}"}
