#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the queue API unit and integration suites and every queue CLI path
# with request coverage for the changed-line gate. Every PHP process, the
# CLI children included, loads tests/Helpers/RequestCoverage.php through an
# extra ini file and writes one report into the output directory. Uses the
# job's MariaDB server (CACTI_DQ_DB_*) for two disposable databases,
# cacti_queue_test and cacti_queue_e2e, and a temporary include/config.php.
set -euo pipefail

if [[ $# != 1 ]]; then
	printf 'Usage: %s OUTPUT_DIRECTORY\n' "$0" >&2
	exit 2
fi

: "${CACTI_DQ_DB_PORT:?Queue coverage needs the job MariaDB server; set CACTI_DQ_DB_*}"
mkdir -p "$1"
output=$(cd "$1" && pwd)
root=$(pwd)
php=${CACTI_TEST_PHP:-php}
work=$(mktemp -d)
config="$root/include/config.php"
plugin="$root/plugins/queue_e2e"

cleanup() {
	if [[ -f "$work/config.php" ]]; then
		mv "$work/config.php" "$config"
	else
		rm -f "$config"
	fi
	if [[ -L "$plugin" ]]; then
		rm -f "$plugin"
	fi
	rm -rf "$work"
}
trap cleanup EXIT

if [[ -e "$plugin" ]]; then
	printf '%s already exists\n' "$plugin" >&2
	exit 1
fi
if [[ -f "$config" ]]; then
	mv "$config" "$work/config.php"
fi

export CACTI_QUEUE_COVERAGE_HOST=${CACTI_DQ_DB_HOST:-127.0.0.1}
export CACTI_QUEUE_COVERAGE_PORT=$CACTI_DQ_DB_PORT
export CACTI_QUEUE_COVERAGE_USER=${CACTI_DQ_DB_USER:-root}
export CACTI_QUEUE_COVERAGE_PASSWORD=${CACTI_DQ_DB_PASSWORD:-}

"$php" tests/e2e/queue/coverage.php prepare

# Only now do the PHP processes start recording coverage.
mkdir "$work/ini"
printf 'auto_prepend_file=%s\nmemory_limit=2G\n' "$root/tests/Helpers/RequestCoverage.php" > "$work/ini/zz-queue-coverage.ini"
if [[ -n "${CACTI_PR_XDEBUG_EXTENSION:-}" ]]; then
	printf 'zend_extension=%s\n' "$CACTI_PR_XDEBUG_EXTENSION" >> "$work/ini/zz-queue-coverage.ini"
fi
export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$work/ini"
export CACTI_PR_RAW_COVERAGE="$output"
export XDEBUG_MODE=coverage

env -u CACTI_COVERAGE_FILE \
	CACTI_QUEUE_TEST_DSN="mysql:host=$CACTI_QUEUE_COVERAGE_HOST;port=$CACTI_QUEUE_COVERAGE_PORT;dbname=cacti_queue_test" \
	CACTI_QUEUE_TEST_USER="$CACTI_QUEUE_COVERAGE_USER" \
	CACTI_QUEUE_TEST_PASSWORD="$CACTI_QUEUE_COVERAGE_PASSWORD" \
	"$php" include/vendor/bin/pest --configuration=tests/phpunit-queue.xml

{
	printf '<?php\n'
	printf '$database_type = %s;\n' "'mysql'"
	printf '$database_default = %s;\n' "'cacti_queue_e2e'"
	printf '$database_hostname = getenv(%s);\n' "'CACTI_QUEUE_COVERAGE_HOST'"
	printf '$database_username = getenv(%s);\n' "'CACTI_QUEUE_COVERAGE_USER'"
	printf '$database_password = (string) getenv(%s);\n' "'CACTI_QUEUE_COVERAGE_PASSWORD'"
	printf '$database_port = (int) getenv(%s);\n' "'CACTI_QUEUE_COVERAGE_PORT'"
	printf '$database_retries = 5;\n$database_ssl = false;\n$database_persist = false;\n'
	printf '$poller_id = 1;\n$url_path = %s;\n$cacti_session_name = %s;\n' "'/cacti/'" "'CactiQueueCoverage'"
} > "$config"
ln -s "$root/tests/e2e/queue/plugin" "$plugin"

env -u CACTI_COVERAGE_FILE "$php" tests/e2e/queue/coverage.php cli

# The gate refuses a report naming a source it cannot hash, so drop the
# temporary include/config.php, which is gone once this script exits, and
# code a test evaluated, which has no file.
env -u PHP_INI_SCAN_DIR -u CACTI_PR_RAW_COVERAGE "$php" -r '
	foreach (glob($argv[1] . "/*.json") as $report) {
		$data = json_decode(file_get_contents($report), true, 512, JSON_THROW_ON_ERROR);

		foreach (array_keys($data["coverage"] ?? []) as $file) {
			if ($file === $argv[2] || !is_file($file)) {
				unset($data["coverage"][$file], $data["hashes"][$file], $data["html_spans"][$file]);
			}
		}

		file_put_contents($report, json_encode($data, JSON_THROW_ON_ERROR));
	}' "$output" "$config"
