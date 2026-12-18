#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the installer against a real MariaDB: a failed 1.2.30 upgrade and its retry, the browser
# requests that follow a failed run, a stale wizard step, an abandoned install, the settings a
# finished 1.2.31 install left behind and remote data collectors. PHP runs on the host with
# Xdebug; every process, including the CLI scripts the installer starts, publishes request
# coverage to CACTI_PR_COVERAGE_OUTPUT.
#
# PHP        the php command to run (default: php)
# PHP_CHILD  the php command for the processes the installer starts (default: PHP)
# DB_HOST    host the database is reached on from PHP (default: 127.0.0.1)
# DB_PORT    port the disposable MariaDB is published on (default: 13307)
set -euo pipefail
cd "$(dirname "$0")/../.."
root="$PWD"

: "${CACTI_PR_COVERAGE_OUTPUT:?Coverage output directory is required}"
mkdir -p "$CACTI_PR_COVERAGE_OUTPUT"
CACTI_PR_COVERAGE_OUTPUT="$(cd "$CACTI_PR_COVERAGE_OUTPUT" && pwd)"

php_command="${PHP:-php}"
child_command="${PHP_CHILD:-$php_command}"
db_host="${DB_HOST:-127.0.0.1}"
db_port="${DB_PORT:-13307}"
# a throw-away password for a database that only lives for this run
db_secret="$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9')"
container="cacti_installer_coverage_$$"
work="$(mktemp -d)"
config_backup=""
lock_backup=""

cleanup() {
	result=$?
	if [[ -n "$lock_backup" ]]; then mv -f "$lock_backup" composer.lock; fi
	docker rm -f "$container" > /dev/null 2>&1 || true
	if [[ -n "$config_backup" ]]; then
		mv -f "$config_backup" include/config.php
	else
		rm -f include/config.php
	fi
	rm -rf "$work"
	exit "$result"
}
trap cleanup EXIT

fail() {
	printf 'FAIL: %s\n' "$*" >&2
	exit 1
}

# Every PHP process, including the ones the installer starts, publishes request coverage.
export CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT"
export XDEBUG_MODE=coverage
for kind in php:"$php_command" php-child:"$child_command"; do
	cat > "$work/${kind%%:*}" << WRAPPER
#!/bin/sh
exec ${kind#*:} -d memory_limit=2G -d auto_prepend_file=$root/tests/Helpers/RequestCoverage.php "\$@"
WRAPPER
	chmod +x "$work/${kind%%:*}"
done
php_cacti() { "$work/php" "$@"; }

printf 'Scenario: filesystem, database and dependency failures\n'
php_cacti tests/fixtures/Installer/FailurePaths.php
for mode in vendor settings cli-option; do
	status=0
	output="$(php_cacti tests/fixtures/Installer/EntryFailure.php "$mode" 2>&1)" || status=$?
	expected=1
	[[ "$mode" == settings ]] && expected=0
	[[ "$status" == "$expected" && "$output" == "PASS: $mode" ]] || fail "entry-point failure probe: $output"
done
status=0
output="$(php_cacti tests/fixtures/CsrfGuardAvailabilityProbe.php installer 2>&1)" || status=$?
[[ "$status" == 1 && "$output" == *'FATAL: CSRF protection is unavailable'* && "$output" == *'status:500'* && "$output" != *'enabled:'* ]] || fail 'missing request protection did not stop the installer'


db() { docker exec -i -e MYSQL_PWD="$db_secret" "$container" mariadb --batch --skip-column-names -uroot "$@"; }
sql() { db cacti -e "$1"; }

# A command line install that selects no templates and replaces the default tool locations.
# --no-force leaves out --force.
install_cacti() {
	local args=() force=(--force) template tool
	if [[ "${1:-}" == --no-force ]]; then
		force=()
	fi
	for template in install/templates/*.xml.gz; do
		template=$(basename "$template")
		if grep -q "'$template'" install/functions.php; then
			args+=("--template=$template:0")
		fi
	done
	for tool in rrdtool snmpwalk snmpget snmpbulkwalk snmpgetnext snmptrap fping; do
		if grep -q "path_$tool" install/functions.php; then
			args+=("--path=$tool:/usr/bin/true")
		fi
	done
	php_cacti cli/install_cacti.php --accept-eula --install "${force[@]}" --path=php_binary:"$work/php-child" "${args[@]}"
}

reset_database() {
	local ref="$1"
	db -e 'DROP DATABASE IF EXISTS cacti; CREATE DATABASE cacti CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
	git show "$ref:cacti.sql" | db cacti
	sql "UPDATE version SET cacti = '${ref##*/}'"
}

docker run -d --name "$container" -p "127.0.0.1:$db_port:3306" -e MARIADB_ROOT_PASSWORD="$db_secret" \
	mariadb:12.3 --character-set-server=utf8mb4 --collation-server=utf8mb4_unicode_ci > /dev/null
for _ in $(seq 1 60); do
	docker exec "$container" healthcheck.sh --connect --innodb_initialized > /dev/null 2>&1 && break
	sleep 2
done
docker exec "$container" healthcheck.sh --connect --innodb_initialized > /dev/null 2>&1 || fail 'MariaDB did not become ready'

if [[ -f include/config.php ]]; then
	config_backup="$work/config.php.orig"
	cp include/config.php "$config_backup"
fi
# Another suite may leave a root-owned placeholder here (Docker creates one
# for a file bind mount), so replace the file rather than writing into it.
rm -f include/config.php
sed -e "s|\$database_hostname *= *'localhost'|\$database_hostname = '$db_host'|" \
	-e "s|\$database_username *= *'cactiuser'|\$database_username = 'root'|" \
	-e "s|\$database_password *= *'cactiuser'|\$database_password = '$db_secret'|" \
	-e "s|\$database_port *= *3306|\$database_port = $db_port|" \
	include/config.php.dist > include/config.php
mkdir -p log cache

printf 'Scenario: a 1.2.30 upgrade that fails the schema check\n'
reset_database release/1.2.30
printf 'Scenario: installer database and unknown-option diagnostic privacy\n'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php diagnostics)" == 'installer=redacted ordinary=retained unknown=redacted' ]] || fail 'installer diagnostics disclosed a synthetic parameter'

db cacti <<'SQL'
DELIMITER //
CREATE TRIGGER installer_default_failure BEFORE INSERT ON settings FOR EACH ROW
BEGIN
  IF NEW.name = 'installer_fixture_default' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'default write rejected';
  END IF;
END//
DELIMITER ;
SQL
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php defaults)" == 'failed:retryable' ]] || fail 'a failed defaults write was marked complete'
sql 'DROP TRIGGER installer_default_failure'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php defaults)" == 'saved:primed' ]] || fail 'default settings could not be retried'
sql 'DROP TABLE user_auth_row_cache; DROP TABLE poller_output_boost_local_data_ids'

[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php jump)" == 'step=1' ]] || fail 'a request at the first step reached the install step'
[[ "$(sql 'SELECT COUNT(*) FROM settings WHERE name = "install_started"')" == 0 ]] || fail 'a refused step started an install'
reach_output="$(php_cacti tests/fixtures/Installer/StateProbe.php reach)"
[[ "$(printf '%s\n' "$reach_output" | grep -vc '=ok$')" == 0 ]] || fail "the wizard followed a step that does not come next: $reach_output"
# A stored location that does not exist, so the --path given to the installer has an error to resolve
sql 'REPLACE INTO settings (name, value) VALUES ("path_rrdtool", "/nonexistent/rrdtool")'

status=0
output="$(install_cacti 2>&1)" || status=$?
[[ "$status" != 0 ]] || fail 'the upgrade passed with a table missing'
recorded_version="$(sql 'SELECT cacti FROM version')"
[[ "$recorded_version" == 1.2.31 ]] || fail "unexpected failed-upgrade version $recorded_version: $output"
[[ "$(sql 'SELECT value FROM settings WHERE name = "install_error"')" == *user_auth_row_cache* ]] || fail 'the failure was not recorded'

printf 'Scenario: the install page and a page load after the failure\n'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php poll)" == 'step=99' ]] || fail 'the failure report was reset while polled'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php load | tr '\n' ' ')" == 'step=1 links=ok ' ]] || fail 'a fresh page load did not restart the wizard'

printf 'Scenario: retry, then repair\n'
install_cacti > /dev/null && fail 'the retry passed with a table missing'
sql "CREATE TABLE user_auth_row_cache (user_id mediumint(8) NOT NULL default '0', class varchar(20) NOT NULL default '', hash varchar(32) NOT NULL default '0', total_rows int(10) unsigned NOT NULL default '0', time timestamp NOT NULL default CURRENT_TIMESTAMP, PRIMARY KEY (user_id,class,hash)) ENGINE=InnoDB"
install_cacti > /dev/null || fail 'the retry did not complete once the table existed'
[[ "$(sql 'SELECT cacti FROM version')" == 1.3.0 ]] || fail 'the completed upgrade did not record the release'
[[ "$(sql 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = "cacti" AND TABLE_NAME = "poller_output_boost_local_data_ids"')" == 1 ]] || fail 'the Boost run-time table was not created'

printf 'Scenario: running the installer again, and a stale wizard step\n'
install_cacti > /dev/null || fail 'a rerun after a completed install failed'
sql 'REPLACE INTO settings (name, value) VALUES ("install_step", "5")'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php stale)" == 'step=98' ]] || fail 'a stale wizard step reopened the wizard'

printf 'Scenario: a database that has no version yet\n'
sql 'DELETE FROM version'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php empty)" == 'guidance=ok' ]] || fail 'the setup guidance changed'
sql 'INSERT INTO version (cacti) VALUES ("new_install")'
[[ "$(php_cacti tests/fixtures/Installer/StateProbe.php legacy)" == 'legacy=false' ]] || fail 'a new install was mistaken for a legacy database'

printf 'Scenario: an abandoned install and two remote data collectors\n'
sql 'UPDATE version SET cacti = "1.2.31"; DELETE FROM settings WHERE name LIKE "install%"; INSERT INTO settings (name, value) VALUES ("install_step", "97"), ("install_started", "12345"), ("install_updated", "12345"); INSERT INTO poller (id, name, hostname, status, last_update, disabled) VALUES (2, "r2", "r2.invalid", 1, NOW(), ""), (3, "r3", "r3.invalid", 1, NOW(), "")'
install_cacti > /dev/null || fail 'an abandoned install, or a failing collector, stopped the upgrade'
[[ "$(sql 'SELECT cacti FROM version')" == 1.3.0 ]] || fail 'the upgrade after the abandoned step did not record the release'

printf 'Scenario: the settings of a finished 1.2.31 command line install, and the Audit plugin realms\n'
sql 'UPDATE version SET cacti = "1.2.31"; DELETE FROM settings WHERE name LIKE "install%"; INSERT INTO settings (name, value) VALUES ("install_step", "98"), ("install_version", "1.2.31"), ("install_mode", "1"), ("install_started", "12345"), ("install_complete", "12346"); DELETE FROM user_auth_realm WHERE user_id = 3 AND realm_id IN (31, 32); INSERT INTO plugin_config (directory, name, status, version) VALUES ("audit", "Audit", 1, "1.2"); INSERT INTO plugin_realms (plugin, file, display) VALUES ("audit", "audit.php", "Audit Log User"), ("audit", "audit_manage.php", "Audit Log Admin"); INSERT INTO user_auth_realm (realm_id, user_id) SELECT id + 100, 3 FROM plugin_realms WHERE plugin = "audit"'
output="$(install_cacti --no-force 2>&1)" || fail "the install without --force did not upgrade: $output"
[[ "$(sql 'SELECT cacti FROM version')" == 1.3.0 ]] || fail "the install without --force took the old settings for a finished run: $output"
[[ "$(sql 'SELECT GROUP_CONCAT(realm_id ORDER BY realm_id) FROM user_auth_realm WHERE user_id = 3 AND realm_id IN (31, 32)')" == 31,32 ]] || fail 'the holder of the Audit plugin realms lost the Audit Log'

printf 'Scenario: malformed template import returns a failure exit status\n'
printf '<cacti><broken>' > "$work/malformed.xml"
status=0
output="$(php_cacti cli/import_template.php --filename="$work/malformed.xml" 2>&1)" || status=$?
[[ "$status" == 1 && "$output" == *'ERROR: The Template import failed'* ]] || fail "malformed CLI template: $output"

printf 'Scenario: incomplete dependencies stop installation before conversion\n'
sql 'UPDATE version SET cacti = "1.2.31"; DELETE FROM settings WHERE name LIKE "install%"'
lock_backup="$work/composer.lock"
cp composer.lock "$lock_backup"
printf '{broken' > composer.lock
status=0
output="$(install_cacti 2>&1)" || status=$?
mv "$lock_backup" composer.lock
lock_backup=""
[[ "$status" != 0 && "$output" == *'Dependency metadata is missing or invalid'* ]] || fail 'incomplete dependencies did not stop installation'
[[ "$(sql 'SELECT cacti FROM version')" == 1.2.31 ]] || fail 'dependency failure advanced the recorded version'

printf 'PASS installer scenarios\n'
