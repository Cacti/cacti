# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
# Sourced by tests/tools/run_pr_change_tests.sh.

# The lock integration and behaviour suites run the real poller.php and
# poller_recovery.php against the same disposable MariaDB server.
lock_files='^(lib/CactiProcessLock\.php|lib/Lock/.*|lib/poller\.php|poller(_recovery)?\.php|tests/tools/run_lock_integration\.sh)$'
if [[ -n "${CACTI_DQ_DB_PORT:-}" ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq "$lock_files"; then
	lock_password=$(mktemp)
	trap 'rm -f -- "$lock_password"' EXIT
	printf '%s' "${CACTI_DQ_DB_PASSWORD:-}" > "$lock_password"
	CACTI_LOCK_DB_HOST=${CACTI_DQ_DB_HOST:-127.0.0.1} CACTI_LOCK_DB_PORT=$CACTI_DQ_DB_PORT CACTI_LOCK_DB_USER=${CACTI_DQ_DB_USER:-root} \
		CACTI_LOCK_DB_PASSWORD_FILE="$lock_password" CACTI_LOCK_RAW_COVERAGE="$coverage_dir/lock" CACTI_TEST_PHP="$php_binary" \
		bash tests/tools/run_lock_integration.sh
	php_coverage+=("$coverage_dir"/lock/*.json)
fi
