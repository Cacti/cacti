#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Exercises Admin Notifications against a real MariaDB: the 1.3.0 upgrade that moves the debounce
# settings, the same upgrade over the tables of an earlier build, the helper and plugin API probe
# with a remote Data Collector database, and the requests of the Admin Notifications page.  Every
# PHP process publishes request coverage to CACTI_PR_RAW_COVERAGE.
#
# DB_HOST      host of the MariaDB (default: 127.0.0.1)
# DB_PORT      its port (default: 3306)
# DB_USER      a user that may create databases (default: root)
# DB_PASSWORD  its password
# WEB_PORT     port of the PHP web server (default: 18089)
set -euo pipefail
cd "$(dirname "$0")/../.."
root="$PWD"

: "${CACTI_PR_RAW_COVERAGE:?Coverage output directory is required}"
mkdir -p "$CACTI_PR_RAW_COVERAGE"
CACTI_PR_RAW_COVERAGE="$(cd "$CACTI_PR_RAW_COVERAGE" && pwd)"
export CACTI_PR_RAW_COVERAGE
export XDEBUG_MODE=coverage

db_host="${DB_HOST:-127.0.0.1}"
db_port="${DB_PORT:-3306}"
db_user="${DB_USER:-root}"
db_password="${DB_PASSWORD:-}"
web_port="${WEB_PORT:-18089}"
main=cacti_an_coverage
remote=cacti_an_coverage_remote
base="http://127.0.0.1:$web_port"
work="$(mktemp -d)"
config_backup="$work/config.php.orig"
config_staged=false
server=""

cleanup() {
	result=$?
	if [[ -n "$server" ]]; then
		kill "$server" > /dev/null 2>&1 || true
	fi
	if [[ -e "$config_backup" || -L "$config_backup" ]]; then
		# A failed cross-filesystem move can leave a partial copy.
		if [[ "$config_staged" == true || ( ! -e include/config.php && ! -L include/config.php ) ]]; then
			mv -f "$config_backup" include/config.php || exit 1
		fi
	elif [[ "$config_staged" == true ]]; then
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

db() { MYSQL_PWD="$db_password" mysql --no-defaults --batch --skip-column-names -h "$db_host" -P "$db_port" -u "$db_user" "$@"; }
sql() { db "$main" -e "$1"; }
php_cacti() { php -d memory_limit=2G -d display_errors=stderr -d auto_prepend_file="$root/tests/Helpers/RequestCoverage.php" "$@"; }

# the debounce settings an older release kept, and the ones nothing can be recovered from
seed_settings() {
	sql "REPLACE INTO settings (name, value) VALUES
		('debounce_db_offline', UNIX_TIMESTAMP() - 60),
		('debounce_$(printf 'lost' | md5sum | cut -c1-32)', UNIX_TIMESTAMP() - 60),
		('debounce_coverage_plugin_alert', '{\"id\":\"coverage_plugin_alert\",\"timestamp\":1700000000,\"frequency\":600}'),
		('debounce_coverage_unreadable', 'not a state'),
		('ldap_search_account_alert', UNIX_TIMESTAMP() - 30)"
}

# A previous job may leave a read-only config. Move it aside so the
# probe creates its own file and cleanup restores the original mode.
if [[ -f include/config.php || -L include/config.php ]]; then
	mv include/config.php "$config_backup"
fi
config_staged=true

db -e "DROP DATABASE IF EXISTS $main; DROP DATABASE IF EXISTS $remote;
	CREATE DATABASE $main CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
	CREATE DATABASE $remote CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"

# a connection is refused to a database without the version table of a Cacti install
db "$remote" -e "CREATE TABLE version (cacti char(20) NOT NULL DEFAULT '', PRIMARY KEY (cacti)) ENGINE=InnoDB;
	INSERT INTO version (cacti) VALUES ('1.3.0')"

sed -e "s|\$database_default *= *'cacti'|\$database_default = '$main'|" \
	-e "s|\$database_hostname *= *'localhost'|\$database_hostname = '$db_host'|" \
	-e "s|\$database_username *= *'cactiuser'|\$database_username = '$db_user'|" \
	-e "s|\$database_password *= *'cactiuser'|\$database_password = '$db_password'|" \
	-e "s|\$database_port *= *'*3306'*|\$database_port = $db_port|" \
	-e "s|\$url_path *= *'/cacti/'|\$url_path = '/'|" \
	include/config.php.dist > include/config.php
mkdir -p log cache

# db_connect_real() refuses a database without Cacti tables, so the remote collector needs the schema too.
db "$remote" < cacti.sql

printf 'Scenario: a 1.2.31 upgrade moves the debounce settings\n'
git show release/1.2.31:cacti.sql | db "$main"
sql "UPDATE version SET cacti = '1.2.31'"
seed_settings
php_cacti cli/upgrade_database.php --forcever=1.2.31 > "$work/upgrade.log" 2>&1 || { cat "$work/upgrade.log"; fail 'the upgrade failed'; }
[[ "$(sql "SELECT COUNT(*) FROM settings WHERE name LIKE 'debounce\\_%' OR name = 'ldap_search_account_alert'")" == 0 ]] || fail 'debounce settings were left behind'
[[ "$(sql "SELECT CONCAT(source, '/', discovered, '/', frequency) FROM admin_notifications WHERE pattern = 'coverage_plugin_alert'")" == 'unknown/on/600' ]] || fail 'a plugin debounce was not discovered'
[[ "$(sql "SELECT last_sent > 0 FROM admin_notifications WHERE pattern = 'ldap_search_account'")" == 1 ]] || fail 'the LDAP timer was not moved'

printf 'Scenario: the upgrade completes the tables of an earlier build\n'
sql 'ALTER TABLE admin_notifications DROP COLUMN discovered'
sql 'ALTER TABLE admin_notifications_state DROP COLUMN last_logged, DROP COLUMN instance'
seed_settings
php_cacti cli/upgrade_database.php --forcever=1.2.31 > "$work/upgrade.log" 2>&1 || { cat "$work/upgrade.log"; fail 'the second upgrade failed'; }
[[ "$(sql "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '$main' AND (TABLE_NAME, COLUMN_NAME) IN (('admin_notifications', 'discovered'), ('admin_notifications_state', 'instance'), ('admin_notifications_state', 'last_logged'))")" == 3 ]] || fail 'the columns of an earlier build were not added'

printf 'Scenario: the helpers and plugin API, with a remote Data Collector database\n'
CACTI_ADMIN_NOTIFICATIONS_REMOTE_DB="$remote" php_cacti tests/fixtures/Core/AdminNotifications/AdminNotificationsProbe.php > "$work/probe.log" 2>&1 || true
grep -q '^ALL PASSED' "$work/probe.log" || { cat "$work/probe.log"; fail 'the probe failed'; }

printf 'Scenario: the Admin Notifications page\n'
# a development build asks for the installer unless the database carries its development version
dev_version="$(php -r "require 'include/global_constants.php'; echo CACTI_DEV_VERSION;")"
sql "UPDATE version SET cacti = '$dev_version'"
sql "UPDATE user_auth SET password = MD5('admin'), must_change_password = '', password_change = '' WHERE id = 1"
sql "REPLACE INTO settings (name, value) VALUES ('secpass_forceold', ''), ('secpass_expireaccount', '0'), ('secpass_expirepass', '0')"
sql "INSERT INTO admin_notifications (pattern, match_type, name, source, frequency, discovered, last_sent)
	VALUES ('coverage_discovered', 'exact', 'Discovered Debounce', 'unknown', 600, 'on', UNIX_TIMESTAMP()),
		('coverage_registered:', 'prefix', 'Registered', 'coverageplug', 3600, '', UNIX_TIMESTAMP())"
core="$(sql "SELECT id FROM admin_notifications WHERE source = 'core' ORDER BY id LIMIT 1")"
discovered="$(sql "SELECT id FROM admin_notifications WHERE pattern = 'coverage_discovered'")"
registered="$(sql "SELECT id FROM admin_notifications WHERE pattern = 'coverage_registered:'")"

php -S "127.0.0.1:$web_port" -t "$root" -d memory_limit=2G -d display_errors=0 -d log_errors=1 \
	-d error_log="$work/php-errors.log" -d auto_prepend_file="$root/tests/Helpers/RequestCoverage.php" > "$work/server.log" 2>&1 &
server=$!
for _ in $(seq 1 50); do
	curl -s -o /dev/null "$base/index.php" && break
	sleep 0.2
done

jar="$work/cookies"
get() { curl -s -b "$jar" -c "$jar" "$base/$1"; }
post() { local path="$1"; shift; curl -s -b "$jar" -c "$jar" --data-urlencode "__csrf_magic=$token" "$@" "$base/$path"; }
csrf_token() { sed -n "s/.*name='__csrf_magic' value=\"\([^\"]*\)\".*/\1/p" <<< "$(get "$1")" | head -1; }

token="$(csrf_token index.php)"
[[ -n "$token" ]] || fail 'no CSRF token on the login page'
post index.php --data-urlencode action=login --data-urlencode login_username=admin --data-urlencode login_password=admin > /dev/null
token="$(csrf_token admin_notifications.php)"

page="$(get 'admin_notifications.php?header=false')"
grep -q 'Discovered Debounce' <<< "$page" || fail 'the list did not show a discovered notification'
grep -q 'coverage_registered:\*' <<< "$page" || fail 'the list did not show a prefix pattern'
grep -q '_discovered' <<< "$(get 'admin_notifications.php?header=false&filter=coverage&source=unknown&rows=10&page=1&sort_column=name&sort_direction=DESC')" || fail 'the source filter did not keep its notification'
grep -q 'Registered' <<< "$(get 'admin_notifications.php?header=false&rows=-1&source=coverageplug&sort_column=last_sent&sort_direction=ASC')" || fail 'a plugin source did not list its notification'
get 'admin_notifications.php?header=false&clear=1' > /dev/null

grep -q 'frequency' <<< "$(get "admin_notifications.php?action=edit&id=$core&header=false")" || fail 'the edit form of a core notification did not render'
grep -q "name='pattern'" <<< "$(get "admin_notifications.php?action=edit&id=$discovered&header=false")" || fail 'the pattern of a discovery was not editable'
grep -q "name='pattern'" <<< "$(get "admin_notifications.php?action=edit&id=$registered&header=false")" && fail 'the pattern of a registered notification was editable'
get 'admin_notifications.php?action=edit&id=999999&header=false' > /dev/null

save() { post admin_notifications.php --data-urlencode action=save --data-urlencode save_component_notification=1 "$@" > /dev/null; }
save --data-urlencode "id=$discovered" --data-urlencode name='Coverage Renamed' --data-urlencode 'pattern=coverage_renamed*' --data-urlencode frequency=1800 --data-urlencode enabled=on
[[ "$(sql "SELECT CONCAT(name, '/', pattern, '/', match_type, '/', frequency) FROM admin_notifications WHERE id = $discovered")" == 'Coverage Renamed/coverage_renamed/prefix/1800' ]] || fail 'a discovery was not saved'
save --data-urlencode "id=$discovered" --data-urlencode name='' --data-urlencode 'pattern=' --data-urlencode frequency=99
save --data-urlencode "id=$registered" --data-urlencode name='Registered Renamed' --data-urlencode 'pattern=other' --data-urlencode frequency=600
[[ "$(sql "SELECT pattern FROM admin_notifications WHERE id = $registered")" == 'coverage_registered:' ]] || fail 'a registered pattern was changed'
save --data-urlencode "id=$core" --data-urlencode name='Core Renamed' --data-urlencode frequency=0
save --data-urlencode id=999999 --data-urlencode name=Missing --data-urlencode frequency=600

action() { post admin_notifications.php --data-urlencode action=actions --data-urlencode "drp_action=$1" "${@:2}"; }
for drp in 1 2 3 4; do
	action "$drp" --data-urlencode "chk_$core=on" --data-urlencode "chk_$registered=on" > /dev/null
done
action 1 --data-urlencode "chk_$core=on" > /dev/null
selected="a:2:{i:0;s:${#core}:\"$core\";i:1;s:${#registered}:\"$registered\";}"
action 3 --data-urlencode "selected_items=$selected" > /dev/null
[[ "$(sql "SELECT enabled FROM admin_notifications WHERE id = $registered")" == '' ]] || fail 'a notification was not disabled'
action 2 --data-urlencode "selected_items=$selected" > /dev/null
[[ "$(sql "SELECT enabled FROM admin_notifications WHERE id = $registered")" == 'on' ]] || fail 'a notification was not enabled'
action 4 --data-urlencode "selected_items=$selected" --data-urlencode frequency=86400 > /dev/null
[[ "$(sql "SELECT frequency FROM admin_notifications WHERE id = $registered")" == 86400 ]] || fail 'the interval was not changed'
action 1 --data-urlencode "selected_items=$selected" > /dev/null
[[ "$(sql "SELECT COUNT(*) FROM admin_notifications WHERE id IN ($core, $registered)")" == 1 ]] || fail 'delete removed a core notification or kept a plugin one'

post admin_notifications.php --data-urlencode action=reset --data-urlencode filter=coverage --data-urlencode source=unknown > /dev/null
[[ "$(sql "SELECT last_sent FROM admin_notifications WHERE id = $discovered")" == 0 ]] || fail 'reset did not clear the filtered notification'
post admin_notifications.php --data-urlencode action=reset --data-urlencode 'source=bad source' > /dev/null
[[ "$(sql 'SELECT COUNT(*) FROM admin_notifications WHERE last_sent > 0')" == 0 ]] || fail 'reset of every notification left one'

printf 'Scenario: requests the page refuses or that change nothing\n'
post admin_notifications.php --data-urlencode action=save > /dev/null
save --data-urlencode "id=$discovered" --data-urlencode name='Coverage Renamed' --data-urlencode pattern=db_offline --data-urlencode frequency=1800
[[ "$(sql "SELECT pattern FROM admin_notifications WHERE id = $discovered")" == 'coverage_renamed' ]] || fail 'a discovery took the pattern of another notification'
save --data-urlencode "id=$discovered" --data-urlencode name='Coverage Renamed' --data-urlencode 'pattern=coverage_renamed*' --data-urlencode frequency=often
[[ "$(sql "SELECT frequency FROM admin_notifications WHERE id = $discovered")" == 1800 ]] || fail 'an interval that is not offered was saved'
action 4 --data-urlencode "selected_items=a:1:{i:0;s:${#discovered}:\"$discovered\";}" --data-urlencode frequency=often > /dev/null
[[ "$(sql "SELECT frequency FROM admin_notifications WHERE id = $discovered")" == 1800 ]] || fail 'the actions saved an interval that is not offered'
action 2 --data-urlencode chk_999999=on > /dev/null
post admin_notifications.php --data-urlencode action=reset --data-urlencode 'filter[]=coverage' > /dev/null

sql "INSERT INTO admin_notifications (pattern, match_type, name, source, frequency, enabled) VALUES ('coverage_custom', 'exact', 'Custom Interval', 'coverageplug', 45, '')"
custom="$(sql "SELECT id FROM admin_notifications WHERE pattern = 'coverage_custom'")"
grep -q '45 Seconds' <<< "$(get "admin_notifications.php?action=edit&id=$custom&header=false")" || fail 'an interval that is not standard was not offered'
grep -q 'Disabled' <<< "$(get 'admin_notifications.php?header=false&filter=coverage_custom&source=-1')" || fail 'a disabled notification did not show that it is not sent'
grep -q 'No Admin Notifications Found' <<< "$(get 'admin_notifications.php?header=false&filter=nothing_matches_this&source=-1')" || fail 'an empty list did not say so'
sql "DELETE FROM admin_notifications WHERE source = 'core' AND pattern = 'db_offline'"
get 'admin_notifications.php?header=false&clear=1' > /dev/null
[[ "$(sql "SELECT COUNT(*) FROM admin_notifications WHERE source = 'core' AND pattern = 'db_offline'")" == 1 ]] || fail 'the list did not register a missing core notification'

if grep -q 'PHP Fatal' "$work/php-errors.log" 2> /dev/null; then
	cat "$work/php-errors.log"
	fail 'a request ended in a fatal error'
fi

db -e "DROP DATABASE IF EXISTS $main; DROP DATABASE IF EXISTS $remote"
printf 'Admin Notifications coverage passed\n'