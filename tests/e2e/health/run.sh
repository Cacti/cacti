#!/usr/bin/env bash
# Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
set -euo pipefail

compose=(docker compose -p "cacti-health-${GITHUB_RUN_ID:-local}-$$" -f tests/e2e/queue/compose.yml -f tests/e2e/health/compose.yml)
trap '"${compose[@]}" down --volumes --remove-orphans' EXIT
"${compose[@]}" up --detach --build

if [[ "${CACTI_TEST_COVERAGE:-0}" == 1 ]]; then
	: "${CACTI_PR_COVERAGE_OUTPUT:?Missing coverage directory}"
	"${compose[@]}" exec -T app sh -ec 'pecl install xdebug-3.5.3 && docker-php-ext-enable xdebug
	mkdir -p /tmp/cacti-pr-coverage
	printf "%s\n" "xdebug.mode=coverage" "auto_prepend_file=/var/www/html/cacti/tests/Helpers/RequestCoverage.php" > /usr/local/etc/php/conf.d/cacti-coverage.ini'
fi

"${compose[@]}" exec -T app php tests/e2e/health/check.php
"${compose[@]}" exec -T app php tests/e2e/health/page.php

if [[ "${CACTI_TEST_COVERAGE:-0}" == 1 ]]; then
	"${compose[@]}" cp app:/tmp/cacti-pr-coverage/. "$CACTI_PR_COVERAGE_OUTPUT"
fi
