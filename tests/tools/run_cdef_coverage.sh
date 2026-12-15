#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the isolated CDEF resolver suite with request coverage.
set -euo pipefail

php_args=(-d memory_limit=2G)

if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
	php_args+=(-d "zend_extension=$CACTI_PR_XDEBUG_EXTENSION")
fi

CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" XDEBUG_MODE=coverage \
	"${CACTI_TEST_PHP:-php}" "${php_args[@]}" include/vendor/bin/pest --configuration=tests/phpunit-cdef.xml
