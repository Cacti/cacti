#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the data query discovery and reindex MariaDB tests with request coverage.
# They load lib/data_query.php, lib/poller.php, lib/api_device.php, the
# poller_commands.php worker and cacti_snmp_session_walk() from lib/snmp.php as
# source slices, which a PHPUnit coverage report
# cannot attribute to the real files; RequestCoverage maps the slices back.
# Each test process, including the child fixtures, writes one report into the
# output directory. Needs the disposable cacti_dq_test database (CACTI_DQ_DB_*).
set -euo pipefail

if [[ $# != 1 ]]; then
	printf 'Usage: %s OUTPUT_DIRECTORY\n' "$0" >&2
	exit 2
fi

: "${CACTI_DQ_DB_PORT:?Data query coverage needs the cacti_dq_test MariaDB database; set CACTI_DQ_DB_*}"
mkdir -p "$1"
output=$(cd "$1" && pwd)
php_args=(-d memory_limit=2G)

if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
	php_args+=(-d "zend_extension=$CACTI_PR_XDEBUG_EXTENSION")
fi

env -u CACTI_COVERAGE_FILE CACTI_PR_RAW_COVERAGE="$output" XDEBUG_MODE=coverage \
	"${CACTI_TEST_PHP:-php}" "${php_args[@]}" include/vendor/bin/pest --configuration=tests/phpunit-data-query-integration.xml
