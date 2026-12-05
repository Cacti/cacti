#!/usr/bin/env bash
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# +-------------------------------------------------------------------------+
# | Cacti: The Complete RRDtool-based Graphing Solution                     |
# +-------------------------------------------------------------------------+
#
# End-to-end check for the native CSRF guard.  Installs Cacti from this
# checkout behind Apache and PHP-FPM with MariaDB, then runs
# tests/integration/NativeCsrfHttpTest.php against it from a PHP container on
# the same network.
#
# Set OLD_REF to a commit that still has the previous CSRF implementation to
# also serve that commit from a second web container sharing the session
# store, which exercises a page opened before the upgrade and submitted after.
#
# Set CACTI_NATIVE_CSRF_PROJECT to choose the Compose project name; the
# script refuses a project that already exists.
#
# Requires Docker and a populated include/vendor.  Run from a checkout:
#   tests/e2e/native_csrf_docker.sh
#   OLD_REF=<commit> tests/e2e/native_csrf_docker.sh
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
# Override to run several copies side by side or to find the resources later.
PROJECT="${CACTI_NATIVE_CSRF_PROJECT:-cacti_native_csrf_$$}"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/cacti-native-csrf.XXXXXX")"
CONFIG="$REPO_DIR/include/config.php"
CONFIG_BACKUP=""
OLD_REF="${OLD_REF:-}"

# Cleanup removes the project's volumes and image, so never adopt one that
# already exists.
if [ -n "$(docker compose -p "$PROJECT" ps -a -q 2>/dev/null)" ]; then
	echo "Compose project $PROJECT already exists; choose another CACTI_NATIVE_CSRF_PROJECT" >&2
	exit 1
fi

if [ ! -f "$REPO_DIR/include/vendor/autoload.php" ]; then
	echo 'include/vendor is not populated; run composer install first' >&2
	exit 1
fi

if [ -f "$CONFIG" ]; then
	CONFIG_BACKUP="$WORK/config.php.backup"
	cp "$CONFIG" "$CONFIG_BACKUP"
fi

cleanup() {
	docker compose -p "$PROJECT" -f "$WORK/compose.yml" down -v --remove-orphans > /dev/null 2>&1 || true
	docker image rm "${PROJECT}-web" > /dev/null 2>&1 || true
	rm -f "$CONFIG"

	if [ -n "$CONFIG_BACKUP" ]; then
		cp "$CONFIG_BACKUP" "$CONFIG"
	fi

	rm -rf "$WORK"
}

trap cleanup EXIT

umask 077
mkdir -p "$WORK/secrets"
head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$WORK/secrets/db_root_password"
head -c 32 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$WORK/secrets/db_password"
# The client reads the root password from an option file, never from argv.
printf '[client]\nuser=root\npassword=%s\n' "$(cat "$WORK/secrets/db_root_password")" > "$WORK/secrets/root.cnf"
chmod 0644 "$WORK/secrets/db_root_password" "$WORK/secrets/db_password" "$WORK/secrets/root.cnf"
umask 022

# Shared by both web containers; the password comes from the mounted secret.
cat > "$WORK/config.php" <<'PHP'
<?php
$database_type      = 'mysql';
$database_default   = 'cacti';
$database_hostname  = 'db';
$database_username  = 'cacti';
$database_password  = is_readable('/run/secrets/cacti_db_password') ? trim((string) file_get_contents('/run/secrets/cacti_db_password')) : '';
$database_port      = '3306';
$database_retries   = 5;
$database_ssl       = false;
$database_persist   = false;
$poller_id          = 1;
$url_path           = '/cacti/';
$cacti_session_name = 'Cacti';
$cacti_db_session   = false;
PHP
cp "$WORK/config.php" "$CONFIG"

printf 'session.save_path = /var/lib/php/sessions\n' > "$WORK/session.ini"

web_service() {
	local name=$1 tree=$2

	cat <<YAML
  $name:
    image: ${PROJECT}-web
    depends_on: { db: { condition: service_healthy } }
    volumes:
      - $tree:/var/www/html/cacti
      - $REPO_DIR/include/vendor:/var/www/html/cacti/include/vendor:ro
      - $WORK/config.php:/var/www/html/cacti/include/config.php:ro
      - $WORK/secrets/db_password:/run/secrets/cacti_db_password:ro
      - $WORK/session.ini:/usr/local/etc/php/conf.d/zz-native-csrf-session.ini:ro
      - sessions:/var/lib/php/sessions
      - cache_$name:/var/www/html/cacti/cache
      - rra_$name:/var/www/html/cacti/rra
      - log_$name:/var/www/html/cacti/log
YAML
}

{
	cat <<YAML
services:
  db:
    image: mariadb:11.8
    environment:
      MARIADB_ROOT_PASSWORD_FILE: /run/secrets/db_root_password
      MARIADB_DATABASE: cacti
      MARIADB_USER: cacti
      MARIADB_PASSWORD_FILE: /run/secrets/cacti_db_password
      TZ: UTC
    volumes:
      - $REPO_DIR/cacti.sql:/docker-entrypoint-initdb.d/cacti.sql:ro
      - $WORK/secrets/db_root_password:/run/secrets/db_root_password:ro
      - $WORK/secrets/root.cnf:/run/secrets/root.cnf:ro
      - $WORK/secrets/db_password:/run/secrets/cacti_db_password:ro
    tmpfs:
      - /var/lib/mysql
    command: [--character-set-server=utf8mb4, --collation-server=utf8mb4_unicode_ci, --max-heap-table-size=128M, --tmp-table-size=128M, --join-buffer-size=128M]
    healthcheck:
      test: [CMD, healthcheck.sh, --connect, --innodb_initialized]
      interval: 5s
      timeout: 5s
      retries: 30
YAML
	web_service web "$REPO_DIR"

	if [ -n "$OLD_REF" ]; then
		mkdir -p "$WORK/old"
		git -C "$REPO_DIR" archive "$OLD_REF" | tar -x -C "$WORK/old"
		web_service oldweb "$WORK/old"
	fi

	cat <<YAML
  runner:
    image: ${PROJECT}-web
    entrypoint: [sleep, infinity]
    volumes:
      - $REPO_DIR:/var/www/html/cacti
      - $WORK/config.php:/var/www/html/cacti/include/config.php:ro
volumes:
  sessions: {}
  cache_web: {}
  rra_web: {}
  log_web: {}
  cache_oldweb: {}
  rra_oldweb: {}
  log_oldweb: {}
YAML
} > "$WORK/compose.yml"

compose() {
	docker compose -p "$PROJECT" -f "$WORK/compose.yml" "$@"
}

echo 'Building the web image...'
docker build --quiet -t "${PROJECT}-web" "$REPO_DIR/docker" > /dev/null

echo 'Starting the stack...'
compose up -d --wait db
compose up -d

services=(web)

if [ -n "$OLD_REF" ]; then
	services+=(oldweb)
fi

for service in "${services[@]}"; do
	compose exec -T "$service" sh -c '
		chown www-data:www-data /var/lib/php/sessions && chmod 1733 /var/lib/php/sessions
		mkdir -p cache/boost cache/mibcache cache/realtime cache/spikekill
		chown -R www-data:www-data cache rra log
		[ -x /usr/bin/fping ] || ln -s /bin/true /usr/bin/fping'
done

echo 'Installing Cacti...'
compose exec -T db sh -c 'mariadb --defaults-extra-file=/run/secrets/root.cnf cacti -e "REPLACE INTO settings (name, value) VALUES (\"path_fping\", \"/bin/true\")"'
compose exec -T -u www-data web php cli/install_cacti.php --accept-eula --install --force > /dev/null
compose exec -T db sh -c 'mariadb --defaults-extra-file=/run/secrets/root.cnf cacti -e "UPDATE user_auth SET must_change_password = \"\" WHERE id = 1"'

for service in "${services[@]}"; do
	ready=0

	for attempt in $(seq 1 30); do
		if compose exec -T runner php -r "exit(@file_get_contents('http://$service/cacti/index.php') === false ? 1 : 0);"; then
			ready=1
			break
		fi

		sleep 2
	done

	if [ "$ready" -ne 1 ]; then
		echo "$service did not answer after 30 attempts" >&2
		exit 1
	fi
done

old_url=''

if [ -n "$OLD_REF" ]; then
	old_url='http://oldweb/cacti'
fi

compose exec -T -e CACTI_CSRF_IT_URL=http://web/cacti -e CACTI_CSRF_IT_OLD_URL="$old_url" runner \
	php include/vendor/bin/pest --configuration=tests/phpunit.xml tests/integration/NativeCsrfHttpTest.php
