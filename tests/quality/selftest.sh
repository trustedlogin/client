#!/usr/bin/env bash
# Checks the two report scripts against a small repository and an Infection log made for the purpose.

set -euo pipefail

PHP="${TL_PHP:-php}"
HERE="$(cd "$(dirname "$0")" && pwd)"
WORK="$(cd "$(mktemp -d)" && pwd -P)"
REPO="$WORK/repo"
FAILED=0

trap 'rm -rf "$WORK"' EXIT

# The reports must hold up without the git settings run.sh exports.
unset GIT_CONFIG_COUNT

expect() {
	if ! grep -q -E -- "$2" <<< "$3"; then
		echo "FAIL: $1: nothing matches \"$2\"" >&2
		FAILED=1
	fi
}

refuse() {
	if grep -q -E -- "$2" <<< "$3"; then
		echo "FAIL: $1: something matches \"$2\"" >&2
		FAILED=1
	fi
}

commit() {
	git -c user.name=selftest -c user.email=selftest@example.invalid commit -q -m "$1"
}

mkdir -p "$REPO/src" "$REPO/other" "$REPO/tests/quality"
cp "$HERE/changed-lines.php" "$HERE/mutants.php" "$REPO/tests/quality/"
cd "$REPO"

git init -q
git checkout -q -b base
printf '<?php\nfunction kept() {\n\t$a = 1;\n\treturn $a;\n}\n' > src/Kept.php
printf '<?php\nfunction old() {\n\treturn 1;\n}\n' > src/Old.php
printf '<?php\nfunction gone() {}\n' > src/Gone.php
printf 'a { color: red; }\n' > src/style.css
printf '<?php\n' > other/Outside.php
git add src other
commit base

# One edited line and one new line, a renamed and edited file, a deleted file, and two files the report leaves out.
git checkout -q -b work
printf '<?php\nfunction kept() {\n\t$a = 2;\n\t$a += 1;\n\treturn $a;\n}\n' > src/Kept.php
mkdir src/sub
git mv src/Old.php src/sub/New.php
printf '<?php\nfunction old() {\n\treturn 2;\n}\n' > src/sub/New.php
git rm -q src/Gone.php
printf 'a { color: blue; }\n' > src/style.css
printf '<?php\n// Changed.\n' > other/Outside.php
git add src other
commit work

# A developer's own git settings must not empty the report.
git config diff.noprefix true
git config diff.renames true

cat > "$WORK/multisite.xml" <<EOF
<?xml version="1.0"?>
<coverage><project>
	<file name="$REPO/src/Kept.php">
		<line num="3" type="stmt" count="1"/>
		<line num="4" type="stmt" count="0"/>
		<line num="5" type="stmt" count="1"/>
	</file>
	<file name="$REPO/src/sub/New.php"><line num="3" type="stmt" count="0"/></file>
</project></coverage>
EOF

cat > "$WORK/unit.xml" <<EOF
<?xml version="1.0"?>
<coverage><project>
	<file name="$REPO/src/Kept.php">
		<line num="3" type="stmt" count="0"/>
		<line num="4" type="stmt" count="0"/>
	</file>
</project></coverage>
EOF

FULL="$("$PHP" tests/quality/changed-lines.php base "$WORK/multisite.xml" "$WORK/unit.xml")"

expect 'coverage, edited file' 'src/Kept\.php +2 +1 +50\.0%' "$FULL"
expect 'coverage, renamed file' 'src/sub/New\.php +1 +0 +0\.0%' "$FULL"
expect 'coverage, total' 'Total +3 +1 +33\.3%' "$FULL"
expect 'coverage, new line no test runs' 'src/Kept\.php:4 ' "$FULL"
expect 'coverage, renamed line no test runs' 'src/sub/New\.php:3 ' "$FULL"
expect 'coverage, one suite' 'Run only by the multisite suite: src/Kept\.php lines 3$' "$FULL"
refuse 'coverage, files left out' 'Gone\.php|Old\.php|style\.css|Outside\.php' "$FULL"

TOTALS="$(GITHUB_STEP_SUMMARY="$WORK/coverage.md" "$PHP" tests/quality/changed-lines.php base "$WORK/multisite.xml" "$WORK/unit.xml" --totals-only)"

expect 'coverage totals, total' 'Total +3 +1 +33\.3%' "$TOTALS"
refuse 'coverage totals, file names' '\.php' "$TOTALS"
expect 'coverage summary, total' '\| Total \| 3 \| 1 \| 33\.3% \|' "$(cat "$WORK/coverage.md")"
refuse 'coverage summary, file names' '\.php' "$(cat "$WORK/coverage.md")"

mutant() {
	printf '{"mutator":{"mutatorName":"%s","originalFilePath":"%s/src/%s","originalStartLine":%d},"diff":"@@ @@\\n-    return true;\\n+    return false;"}' "$1" "$REPO" "$2" "$3"
}

cat > "$WORK/mutation.json" <<EOF
{
	"stats": {
		"totalMutantsCount": 7, "killedCount": 1, "killedByStaticAnalysisCount": 0, "notCoveredCount": 1,
		"escapedCount": 2, "errorCount": 1, "syntaxErrorCount": 0, "skippedCount": 1, "ignoredCount": 0,
		"timeOutCount": 1, "msi": 50, "mutationCodeCoverage": 80, "coveredCodeMsi": 62.5
	},
	"escaped": [$(mutant TrueValue Escaped.php 12), $(mutant TrueValue Escaped.php 12)],
	"timeouted": [$(mutant TrueValue Slow.php 7)],
	"killed": [$(mutant TrueValue Caught.php 3)],
	"killedByStaticAnalysis": [],
	"errored": [$(mutant TrueValue Broken.php 9)],
	"syntaxErrors": [],
	"uncovered": [$(mutant TrueValue Unrun.php 21)],
	"ignored": []
}
EOF

FULL="$("$PHP" tests/quality/mutants.php "$WORK/mutation.json")"

expect 'mutants, counts' '7 mutants' "$FULL"
expect 'mutants, counts' '1 caught, 2 not caught, 1 on lines no test runs, 1 timed out, 1 errors, 1 skipped' "$FULL"
expect 'mutants, not caught' 'src/Escaped\.php:12 \[TrueValue\]' "$FULL"
expect 'mutants, two of one kind on one line' 'Not caught \(2\)' "$FULL"
expect 'mutants, on lines no test runs' 'src/Unrun\.php:21 \[TrueValue\]' "$FULL"
expect 'mutants, timed out' 'src/Slow\.php:7 \[TrueValue\]' "$FULL"
expect 'mutants, errors' 'src/Broken\.php:9 \[TrueValue\]' "$FULL"
refuse 'mutants, caught ones stay out' 'Caught\.php' "$FULL"

TOTALS="$(GITHUB_STEP_SUMMARY="$WORK/mutants.md" "$PHP" tests/quality/mutants.php "$WORK/mutation.json" --totals-only)"

expect 'mutant totals, counts' '1 caught, 2 not caught' "$TOTALS"
refuse 'mutant totals, file names' '\.php' "$TOTALS"
expect 'mutant summary, counts' '7 mutants: 1 caught' "$(cat "$WORK/mutants.md")"
refuse 'mutant summary, file names' '\.php' "$(cat "$WORK/mutants.md")"

printf '{"stats":{"totalMutantsCount":0}}' > "$WORK/none.json"
expect 'mutants, none' 'nothing to break' "$("$PHP" tests/quality/mutants.php "$WORK/none.json")"

MISSING="$("$PHP" tests/quality/mutants.php "$WORK/no-such-log.json" 2>&1 || true)"

expect 'mutants, missing log' 'Usage:' "$MISSING"
refuse 'mutants, missing log' 'Warning' "$MISSING"

if [ "$FAILED" -ne 0 ]; then
	exit 1
fi

echo "The report scripts read the sample repository and log as expected."
