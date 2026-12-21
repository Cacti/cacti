#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the console component suites (tests/phpunit-cli-coverage.xml) with
# coverage of the console and its helpers, bin/cacti, cli/ and poller.php. Every PHP process writes its
# own report, including the scripts the CLI and integration tests start.
#
# With OUTPUT_DIRECTORY the reports are raw Xdebug JSON for
# run_pr_change_tests.sh; without it they are request reports written to
# CACTI_PR_RAW_COVERAGE for run_request_coverage.sh.
#
# The integration tests need a MariaDB account that may create the
# cacti_console_test database: set CACTI_CONSOLE_DB_*, or the CACTI_DQ_DB_*
# settings the coverage workflows already provide. They also write
# include/config.php, so run this in a checkout without one.
set -euo pipefail

if [[ $# -gt 1 ]]; then
	printf 'Usage: %s [OUTPUT_DIRECTORY]\n' "$0" >&2
	exit 2
fi

# Resolve the output directory before moving to the repository root.
if [[ $# -eq 1 ]]; then
	mkdir -p "$1"
	output=$(cd "$1" && pwd)
fi
cd "$(dirname "$0")/../.."

ini_dir=$(mktemp -d)
trap 'rm -rf -- "$ini_dir"' EXIT
{
	printf 'auto_prepend_file="%s/tests/Helpers/ConsoleProcessCoverage.php"\n' "$PWD"
	printf 'xdebug.mode=coverage\nmemory_limit=1G\n'
	if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
		printf 'zend_extension="%s"\n' "$CACTI_PR_XDEBUG_EXTENSION"
	fi
} > "$ini_dir/console-tests.ini"
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$ini_dir"
export CACTI_CONSOLE_COVERAGE=1
# Both changed-line gates consume line hits. Xdebug branch tracing crashes
# while exercising the process runner, before it writes a coverage report.
export CACTI_COVERAGE_LINES_ONLY=1
export XDEBUG_MODE=coverage

if [[ -n "${output:-}" ]]; then
	export CACTI_CONSOLE_NATIVE_COVERAGE="$output"
	unset CACTI_PR_RAW_COVERAGE
fi

if [[ -z "${CACTI_CONSOLE_DB_PORT:-}" && -n "${CACTI_DQ_DB_PORT:-}" ]]; then
	export CACTI_CONSOLE_DB_HOST="${CACTI_DQ_DB_HOST:-127.0.0.1}"
	export CACTI_CONSOLE_DB_PORT="$CACTI_DQ_DB_PORT"
	export CACTI_CONSOLE_DB_USER="${CACTI_DQ_DB_USER:-root}"
	export CACTI_CONSOLE_DB_PASSWORD="${CACTI_DQ_DB_PASSWORD:-}"
fi

suite=(env -u CACTI_COVERAGE_FILE "${CACTI_TEST_PHP:-php}" include/vendor/bin/pest --configuration=tests/phpunit-cli-coverage.xml)

# The test that hands bin/cacti's terminal to a legacy script needs a
# terminal on stdin, stdout and stderr; util-linux script(1) gives the suite
# a pseudo-terminal. Without it that test is skipped.
if script --version 2>/dev/null | grep -q util-linux; then
	script --quiet --return --flush --command "$(printf '%q ' "${suite[@]}")" /dev/null
else
	"${suite[@]}"
fi
