#!/usr/bin/env bash
# Exercise Token Lifetime and the password pages against the disposable Cacti stack.
set -euo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd)
export HOST_PORT="${HOST_PORT:-18421}"
compose=(docker compose -f "$root/tests/e2e/docker-compose.yml" -p "cacti_auth_session_${BASHPID:-$$}")
if [[ "${CACTI_TEST_COVERAGE:-0}" == 1 ]]; then export CACTI_PR_RAW_COVERAGE=/tmp/cacti-pr-coverage; fi
trap '"${compose[@]}" down --volumes --remove-orphans >/dev/null 2>&1 || true' EXIT
"${compose[@]}" up -d --build --wait
CACTI_AUTH_TEST_PASSWORD=$(openssl rand -hex 20)
CACTI_AUTH_TEST_SECRET=$(LC_ALL=C tr -dc 'A-Z2-7' < <(openssl rand 4096) | cut -c1-16)
CACTI_AUTH_TEST_USER='admin'
CACTI_AUTH_TEST_URL="http://127.0.0.1:$HOST_PORT"
export CACTI_AUTH_TEST_PASSWORD CACTI_AUTH_TEST_SECRET CACTI_AUTH_TEST_USER CACTI_AUTH_TEST_URL
hash=$(php -r 'echo password_hash(getenv("CACTI_AUTH_TEST_PASSWORD"), PASSWORD_DEFAULT);')
"${compose[@]}" exec -T mariadb mariadb -ucactiuser -pcactiuser cacti <<SQL
UPDATE user_auth SET password='$hash', must_change_password='', password_change='', tfa_enabled='on', tfa_secret='$CACTI_AUTH_TEST_SECRET' WHERE id=1;
REPLACE INTO settings(name,value) VALUES ('auth_method','1'),('secpass_2fa_enabled','on'),('secpass_2fatime','1');
SQL
cd "$root"
php include/vendor/bin/pest --configuration tests/phpunit.xml --do-not-cache-result --fail-on-skipped --fail-on-empty-test-suite tests/integration/AuthSessionLifetimeTest.php
if [[ "${CACTI_TEST_COVERAGE:-0}" == 1 ]]; then
	mkdir -p "${CACTI_PR_COVERAGE_OUTPUT:?Coverage directory is required}"
	"${compose[@]}" cp cacti:/tmp/cacti-pr-coverage/. "$CACTI_PR_COVERAGE_OUTPUT"
fi
