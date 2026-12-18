#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Runs the lock integration and behaviour suites against a disposable MariaDB
# server. Point it only at a throwaway server: it drops and recreates the
# CACTI_LOCK_DB_NAME and CACTI_LOCK_DB_NAME_bdd databases. The behaviour scenarios start the real poller.php, so this stages a
# copy of the tree with its own include/config.php and a fresh Cacti schema;
# the checkout itself is not modified.
#
# Needs: CACTI_LOCK_DB_HOST, CACTI_LOCK_DB_USER, CACTI_LOCK_DB_PASSWORD_FILE
# (a file holding the password), optional CACTI_LOCK_DB_PORT (3306),
# CACTI_LOCK_DB_NAME (cacti_lock_test), CACTI_LOCK_FLOCK_DIR (a directory
# on the volume the flock tests share) and CACTI_LOCK_CACHE_DIR (an empty
# directory to use as the staged tree's cache path, on a file system where
# chown works; the lock directory ownership scenarios need it, and root). With CACTI_LOCK_RAW_COVERAGE set to a
# directory, every PHP process of the staged tree writes request coverage
# there, mapped back to this checkout for tests/tools/report_changed_coverage.py.
set -euo pipefail

: "${CACTI_LOCK_DB_HOST:?set CACTI_LOCK_DB_HOST}"
: "${CACTI_LOCK_DB_USER:?set CACTI_LOCK_DB_USER}"
: "${CACTI_LOCK_DB_PASSWORD_FILE:?set CACTI_LOCK_DB_PASSWORD_FILE}"
port=${CACTI_LOCK_DB_PORT:-3306}
name=${CACTI_LOCK_DB_NAME:-cacti_lock_test}
php=${CACTI_TEST_PHP:-php}
root=$(pwd)

stage=$(mktemp -d)
trap 'rm -rf -- "$stage"' EXIT
# The service-user scenarios read the staged tree as another uid.
chmod 0755 "$stage"

# Creates the two databases and loads the Cacti schema into the staged one.
CACTI_LOCK_DB_PORT=$port CACTI_LOCK_DB_NAME=$name "$php" -r '
	$password = trim((string) file_get_contents(getenv("CACTI_LOCK_DB_PASSWORD_FILE")));
	$pdo = new PDO("mysql:host=" . getenv("CACTI_LOCK_DB_HOST") . ";port=" . getenv("CACTI_LOCK_DB_PORT"), getenv("CACTI_LOCK_DB_USER"), $password,
		[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_MULTI_STATEMENTS => true]);
	$name = getenv("CACTI_LOCK_DB_NAME");
	$pdo->exec("DROP DATABASE IF EXISTS `{$name}_bdd`");
	$pdo->exec("CREATE DATABASE `{$name}_bdd`");
	$pdo->exec("CREATE DATABASE IF NOT EXISTS `$name`");
	$pdo->exec("USE `{$name}_bdd`");
	$statement = $pdo->query(file_get_contents("cacti.sql"));
	do {
	} while ($statement->nextRowset());
	// The behaviour suite runs the real poller.php, which starts the automation
	// master; the stock schema ships an enabled network that must never be scanned.
	$pdo->exec("UPDATE automation_networks SET enabled = \"\"");
'

tar --exclude=./.git --exclude=./cache/locks --exclude=./include/vendor --exclude=./node_modules --exclude=./tests/e2e/node_modules -cf - . | tar -xf - -C "$stage"
if [[ $(id -u) -eq 0 ]]; then
	# As root the service-user scenarios run the staged tree as uid 65534,
	# which may not be able to reach the checkout (on GitHub runners
	# /home/runner is 0750), so the staged tree gets its own copy of vendor
	# and is made readable for everyone.
	cp -a "$root/include/vendor" "$stage/include/vendor"
	chmod -R a+rX "$stage"
else
	ln -s "$root/include/vendor" "$stage/include/vendor"
fi
mkdir -p "$stage/log" "$stage/rra"
cache=${CACTI_LOCK_CACHE_DIR:-$stage/cache}
if [[ "$cache" != "$stage/cache" ]]; then
	cp -a "$stage/cache/." "$cache/"
	chmod 0755 "$cache"
fi
mkdir -m 0700 "$cache/locks"
touch "$stage/log/cacti.log"

cat > "$stage/include/config.php" <<PHP
<?php
\$database_type     = 'mysql';
\$database_default  = '${name}_bdd';
\$database_hostname = '$CACTI_LOCK_DB_HOST';
\$database_username = '$CACTI_LOCK_DB_USER';
\$database_password = trim((string) file_get_contents('$CACTI_LOCK_DB_PASSWORD_FILE'));
\$database_port     = $port;
\$database_retries  = 5;
\$database_ssl      = false;
\$database_persist  = false;
\$cache_path        = '$cache';
\$poller_id         = (int) (getenv('CACTI_LOCK_POLLER_ID') ?: 1);

// A remote collector reaches the main database through the rdatabase_* settings.
if (\$poller_id > 1) {
	\$rdatabase_type     = 'mysql';
	\$rdatabase_default  = \$database_default;
	\$rdatabase_hostname = \$database_hostname;
	\$rdatabase_username = \$database_username;
	\$rdatabase_password = \$database_password;
	\$rdatabase_port     = \$database_port;
}
\$url_path          = '/cacti/';
\$cacti_session_name = 'Cacti';
\$cacti_db_session  = false;
\$disable_log_rotation = true;
PHP

coverage=${CACTI_LOCK_RAW_COVERAGE:-}
if [[ -n "$coverage" ]]; then
	mkdir -p "$coverage"
	coverage=$(cd "$coverage" && pwd)
	printf 'auto_prepend_file="%s/tests/Helpers/RequestCoverage.php"\nxdebug.mode=coverage\n' "$stage" > "$stage/lock-coverage.ini"
	export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$stage" CACTI_PR_RAW_COVERAGE="$coverage" XDEBUG_MODE=coverage
fi

export CACTI_LOCK_DB_DSN="mysql:host=$CACTI_LOCK_DB_HOST;port=$port;dbname=$name"
export CACTI_LOCK_CACTI_ROOT="$stage"
export CACTI_LOCK_CACHE_PATH="$cache"
export CACTI_LOCK_CACTI_DSN="mysql:host=$CACTI_LOCK_DB_HOST;port=$port;dbname=${name}_bdd"

"$php" include/vendor/bin/pest --configuration=tests/phpunit-lock.xml --testsuite=Integration,Behaviour "$@"

# The staged copy is identical to this checkout; credit the checkout's files.
if [[ -n "$coverage" ]]; then
	CACTI_LOCK_STAGE="$stage" CACTI_LOCK_ROOT="$root" "$php" -n -r '
		[$stage, $root] = [getenv("CACTI_LOCK_STAGE"), getenv("CACTI_LOCK_ROOT")];
		$map = static fn (array $rows) : array => array_combine(array_map(static fn (string $file) : string => str_starts_with($file, $stage . "/") ? $root . substr($file, strlen($stage)) : $file, array_keys($rows)), $rows);
		foreach (glob($argv[1] . "/*.json") as $report) {
			$data = json_decode(file_get_contents($report), true, flags: JSON_THROW_ON_ERROR);
			if (($data["root"] ?? "") !== $stage) {
				continue;
			}
			$data["root"] = $root;
			foreach (["coverage", "hashes", "html_spans"] as $field) {
				$data[$field] = $map($data[$field] ?? []);
			}
			// Files only the staged copy has (its include/config.php) credit nothing here.
			foreach (array_keys($data["coverage"]) as $file) {
				if (!is_file($file) || hash_file("sha256", $file) !== ($data["hashes"][$file] ?? null)) {
					unset($data["coverage"][$file], $data["hashes"][$file], $data["html_spans"][$file]);
				}
			}
			file_put_contents($report, json_encode($data, JSON_THROW_ON_ERROR));
		}
	' "$coverage"
fi
