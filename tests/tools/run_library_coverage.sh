#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
set -euo pipefail

# Use a fresh directory so a failed producer cannot inherit a previous report.
out=${1:?Specify a new output directory}
: "${CACTI_TEST_DB_HOST:?Select a disposable MariaDB server}"
mkdir "$out"
mkdir "$out/raw"
git diff --quiet HEAD -- lib composer.lock
git rev-parse HEAD > "$out/revision"
export XDEBUG_MODE=coverage
unset CACTI_PR_RAW_COVERAGE CACTI_COVERAGE_FILE CACTI_BIND_REAL_DB
pest=(php include/vendor/bin/pest --fail-on-empty-test-suite --fail-on-risky)
strict=("${pest[@]}" --fail-on-skipped)

# Keep real-server opt-ins local to the three files that own their databases.
(
	unset CACTI_TEST_DB_HOST CACTI_TEST_DB_PORT CACTI_TEST_DB_USER CACTI_TEST_DB_PASS
	"${pest[@]}" --configuration=tests/phpunit.xml --testsuite=Unit,Integration --display-warnings \
		--log-junit="$out/baseline.junit.xml" --coverage-clover="$out/baseline.xml" --coverage-text
) | tee "$out/coverage-summary.txt"

CACTI_PR_RAW_COVERAGE="$out/raw" CACTI_BIND_REAL_DB=1 "${strict[@]}" --configuration=tests/phpunit.xml \
	tests/Integration/DbLockRetryMariaDbTest.php tests/Integration/DbPluginHelpersMariaDbTest.php \
	tests/Integration/BindSqlValuesMariaDbTest.php --log-junit="$out/database.junit.xml" --coverage-clover="$out/database.xml"
CACTI_PR_RAW_COVERAGE="$out/raw" "${strict[@]}" --configuration=tests/phpunit.xml \
	tests/Unit/Core/ManagementSaveTest.php --log-junit="$out/management.junit.xml"
php tests/tools/normalize_request_coverage.php "$out/raw" "$out/normalized" "$out/baseline.xml"

# Run clean controls before the mutation jobs. Only these unmodified sources contribute hits.
"${strict[@]}" --configuration=tests/phpunit-csrf-coverage.xml --testsuite='CSRF coverage' \
	--log-junit="$out/security.junit.xml" --coverage-clover="$out/security.xml"
"${strict[@]}" --configuration=tests/phpunit-clock.xml \
	--log-junit="$out/clock.junit.xml" --coverage-clover="$out/clock.xml"
python3 tests/tools/report_library_coverage.py "$out" --minimum "${COVERAGE_MIN_STATEMENT_PCT:-0}"
