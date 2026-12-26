#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
set -euo pipefail

compose=(docker compose -p "cacti-rrd-health-${GITHUB_RUN_ID:-local}-$$" -f tests/e2e/queue/compose.yml)
trap '"${compose[@]}" down --volumes --remove-orphans --rmi local' EXIT
"${compose[@]}" up --detach --build --no-deps app
php_args=(-d memory_limit=2G)

if [[ "${CACTI_TEST_COVERAGE:-0}" == 1 ]]; then
	: "${CACTI_PR_COVERAGE_OUTPUT:?Missing coverage directory}"
	"${compose[@]}" exec -T app sh -ec 'pecl install xdebug-3.5.3 && docker-php-ext-enable xdebug
	mkdir -p /tmp/cacti-pr-coverage'
	php_args+=(-d xdebug.mode=coverage -d auto_prepend_file=/var/www/html/cacti/tests/Helpers/RequestCoverage.php)
fi

"${compose[@]}" exec -T app test -x /usr/bin/rrdtool
"${compose[@]}" exec -T app php "${php_args[@]}" include/vendor/bin/pest --configuration=tests/phpunit.xml \
	--cache-directory=/tmp/cache --fail-on-skipped tests/integration/CactiRRDHealthTest.php

if [[ "${CACTI_TEST_COVERAGE:-0}" == 1 ]]; then
	"${compose[@]}" cp app:/tmp/cacti-pr-coverage/. "$CACTI_PR_COVERAGE_OUTPUT"
fi
