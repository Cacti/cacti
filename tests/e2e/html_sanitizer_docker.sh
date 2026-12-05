#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
# Run the HTML sanitizer integration test against the real Apache -> PHP ->
# MariaDB Cacti stack. The stack and its volumes are removed afterwards.
#
#   bash tests/e2e/html_sanitizer_docker.sh
#
# Pest runs on the stack's network with the composer dev dependencies in the
# working tree's include/vendor; the script fails when Pest runs no test or
# skips one (the tests skip themselves when the stack is not reachable).
# CACTI_TEST_PHP_IMAGE selects another PHP 8.3 image with the extensions
# composer.json requires.
# CACTI_E2E_IMAGE reuses a built tests/e2e image with the working tree mounted.
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
COMPOSE_PROJECT="${COMPOSE_PROJECT:-sanitizer_e2e_$$}"
PHP_IMAGE="${CACTI_TEST_PHP_IMAGE:-}"
export HOST_PORT="${HOST_PORT:-18394}"
cd "$SCRIPT_DIR"
DC=(docker compose -p "$COMPOSE_PROJECT" -f docker-compose.yml -f html_sanitizer/compose.override.yml)
build=(--build)
rmi=(--rmi local)
if [[ -n "${CACTI_E2E_IMAGE:-}" ]]; then
	DC+=(-f html_sanitizer/prebuilt.override.yml)
	build=(--no-build)
	rmi=()
fi
env_file="$(mktemp)"
log="$(mktemp)"
cleanup() {
	"${DC[@]}" down -v --remove-orphans "${rmi[@]}" >/dev/null 2>&1 || true
	rm -f -- "$env_file" "$log"
}
trap cleanup EXIT
"${DC[@]}" up -d "${build[@]}" --wait --wait-timeout 300 cacti
"${DC[@]}" exec -T cacti chown www-data:www-data /var/spool/sanitizer-mail

# Pest runs from the stack's own Cacti image, which has every extension the
# composer platform check requires, with the working tree mounted.
if [[ -z "$PHP_IMAGE" ]]; then
	PHP_IMAGE="${CACTI_E2E_IMAGE:-${COMPOSE_PROJECT}-cacti}"
fi

# The stack's own fixed test credentials, passed through a file rather than
# the command line.
printf '%s\n' \
	'CACTI_TEST_BASE_URL=http://cacti/' \
	'CACTI_TEST_DB_HOST=mariadb' \
	'CACTI_TEST_DB_NAME=cacti' \
	'CACTI_TEST_DB_USER=cactiuser' \
	'CACTI_TEST_DB_PASS=cactiuser' \
	'CACTI_TEST_MAIL_SPOOL=/var/spool/sanitizer-mail' > "$env_file"

# Pest exits 0 when every test skips itself, so require a passing count and no skip.
docker run --rm --network "${COMPOSE_PROJECT}_default" --env-file "$env_file" \
	-v "$ROOT:/work" -v "${COMPOSE_PROJECT}_sanitizer_mail:/var/spool/sanitizer-mail" -w /work \
	--entrypoint php "$PHP_IMAGE" include/vendor/bin/pest --colors=never \
	--configuration=tests/phpunit-html-sanitizer.xml --testsuite='HTML sanitizer integration' | tee "$log"
if ! grep -Eq '^ *Tests: +[1-9][0-9]* passed' "$log" || grep -Eq '^ *Tests:.*(skipped|failed|incomplete)' "$log"; then
	printf 'The HTML sanitizer integration tests did not all run and pass.\n' >&2
	exit 1
fi
