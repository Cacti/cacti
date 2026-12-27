#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Run the REST API's unit tests here and its HTTP and page tests against the
# disposable Cacti stack. Both have their own PHPUnit configuration, so the
# main test run does not cover api/include/rest.
set -euo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
export HOST_PORT="${HOST_PORT:-18437}"
coverage="${CACTI_TEST_COVERAGE:-0}"
cd "$root"

unit=(-d memory_limit=2G)
if [[ "$coverage" == 1 ]]; then
	: "${CACTI_PR_COVERAGE_OUTPUT:?Coverage directory is required}"
	mkdir -p "$CACTI_PR_COVERAGE_OUTPUT"
	if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then unit+=(-d "zend_extension=$CACTI_PR_XDEBUG_EXTENSION"); fi
	unit+=(-d auto_prepend_file="$root/tests/Helpers/RequestCoverage.php")
fi
CACTI_PR_RAW_COVERAGE="${CACTI_PR_COVERAGE_OUTPUT:-}" XDEBUG_MODE=coverage \
	php "${unit[@]}" include/vendor/bin/pest --configuration=tests/phpunit-rest-api.xml --colors=never

compose=(docker compose -f "$root/tests/e2e/docker-compose.yml" -p "cacti_rest_api_${BASHPID:-$$}")
if [[ "$coverage" == 1 ]]; then export CACTI_PR_RAW_COVERAGE=/tmp/cacti-pr-coverage; fi
trap '"${compose[@]}" down --volumes --remove-orphans >/dev/null 2>&1 || true' EXIT
"${compose[@]}" up -d --build --wait
# The stack only loads the schema; the tests also need the templates the installer imports.
# Nothing is recorded meanwhile: the installer runs Composer, which starts again without Xdebug.
"${compose[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti -e "UPDATE version SET cacti = 'new_install'"
"${compose[@]}" exec -T -u www-data -e CACTI_PR_RAW_COVERAGE= -e COMPOSER_HOME=/tmp/composer cacti php cli/install_cacti.php --accept-eula --install --force
# The API refuses plain HTTP by default, and the stack signs in through LDAP.
"${compose[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti <<'SQL'
REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('api_enabled', 'on'), ('rest_api_require_https', '');
SQL
"${compose[@]}" exec -T -u www-data cacti php cli/add_device.php --description='REST API test device' --ip=127.0.0.2 --template=0 --avail=none
# The tests call Cacti's own functions as well, so they run inside; the image has no development packages.
"${compose[@]}" cp include/vendor/. cacti:/var/www/html/include/vendor/
# PHP's own web server, as in rest-api-tests.yml: Apache answers some methods before the API sees them.
"${compose[@]}" exec -d -u www-data -e PHP_CLI_SERVER_WORKERS=8 cacti php -S 127.0.0.1:8080 -t /var/www/html
"${compose[@]}" exec -T cacti curl -s -o /dev/null --retry 30 --retry-delay 1 --retry-connrefused http://127.0.0.1:8080/api/public/index.php/v1/version
"${compose[@]}" exec -T -u www-data -e REST_API_E2E_BASE=http://127.0.0.1:8080/api/public/index.php/v1 cacti \
	php -d memory_limit=2G -d auto_prepend_file=/var/www/html/tests/fixtures/RestApi/http_prepend.php \
	include/vendor/bin/pest --configuration=tests/phpunit-rest-api-http.xml --colors=never --fail-on-skipped --fail-on-empty-test-suite
if [[ "$coverage" == 1 ]]; then
	"${compose[@]}" cp cacti:/tmp/cacti-pr-coverage/. "$CACTI_PR_COVERAGE_OUTPUT"
fi
