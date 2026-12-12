#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the rate limiter unit, integration and behaviour suites and records the
# line coverage of lib/RateLimiter from every PHP process they start.
#
#   run_rate_limiter_coverage.sh OUTPUT_DIR   native JSON reports for report_changed_coverage.py
#   run_rate_limiter_coverage.sh              request reports into $CACTI_PR_RAW_COVERAGE
#
# The database tests use CACTI_RATELIMIT_DB_* or, failing that, CACTI_DQ_DB_*;
# without either they are skipped and the database storage stays uncovered.
set -euo pipefail

ini_dir=$(mktemp -d)
trap 'rm -rf -- "$ini_dir"' EXIT
{
	printf 'auto_prepend_file="%s/tests/Helpers/RateLimiter/ProcessCoverage.php"\n' "$PWD"
	printf 'xdebug.mode=coverage\nmemory_limit=1G\n'
	if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
		printf 'zend_extension="%s"\n' "$CACTI_PR_XDEBUG_EXTENSION"
	fi
} > "$ini_dir/rate-limiter-tests.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$ini_dir"
export CACTI_RATELIMIT_COVERAGE=1
# Line hits are all the gates read. Branch checking makes the 10,000-attempt
# integration test take about fifteen minutes instead of under one.
export CACTI_COVERAGE_LINES_ONLY=1
export XDEBUG_MODE=coverage
if [[ $# -ge 1 ]]; then
	mkdir -p "$1"
	CACTI_RATELIMIT_NATIVE_COVERAGE=$(cd "$1" && pwd)
	export CACTI_RATELIMIT_NATIVE_COVERAGE
fi

"${CACTI_TEST_PHP:-php}" include/vendor/bin/pest --configuration=tests/phpunit-rate-limiter.xml > /dev/null
