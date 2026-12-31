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
# End-to-end check for the safe-triage redaction flow (#7358). Boots the Cacti
# Docker stack, then runs support_triage_probe.php inside the web container to
# confirm the redacted diagnostics report masks the RSA fingerprint and never
# leaks the database host or password (when non-default), while the
# unredacted report contains the full RSA fingerprint.
#
# Requires Docker. Run from a checkout: tests/e2e/support_triage_docker.sh
set -euo pipefail

COMPOSE_PROJECT="cacti_support_triage_e2e_$$"
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/../.." && pwd)"
ENV_FILE="$REPO_DIR/.env.support-triage-e2e"
WEB_PORT=18085
DB_PORT=13311
CONFIG_EXISTED=0
CONFIG_BACKUP=""

if [ -f "$REPO_DIR/include/config.php" ]; then
	CONFIG_EXISTED=1
	# Rename instead of copying: the owner and mode must survive for the
	# web server, and the host user may not be able to read the file.
	# The .php name keeps a leftover backup from being served as text.
	CONFIG_BACKUP="$REPO_DIR/include/.config.$$.backup.php"
	mv "$REPO_DIR/include/config.php" "$CONFIG_BACKUP"
fi

cleanup() {
	cd "$REPO_DIR"
	docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" down -v --remove-orphans 2>/dev/null || true
	rm -f "$ENV_FILE"

	if [ "$CONFIG_EXISTED" -eq 1 ] && [ -n "$CONFIG_BACKUP" ] && [ -f "$CONFIG_BACKUP" ]; then
		# The entrypoint may have created a container-owned config.php that cp
		# cannot open for writing; the host user can still unlink it.
		rm -f "$REPO_DIR/include/config.php"
		mv "$CONFIG_BACKUP" "$REPO_DIR/include/config.php"
	elif [ "$CONFIG_EXISTED" -eq 0 ]; then
		rm -f "$REPO_DIR/include/config.php"
	fi
}

trap cleanup EXIT

cd "$REPO_DIR"

cat > "$ENV_FILE" <<EOF
WEB_PORT=$WEB_PORT
DB_ROOT_PASSWORD=testroot
DB_NAME=cacti
DB_USER=cacti
DB_PASSWORD=testpass
DB_PORT=$DB_PORT
TIMEZONE=UTC
PHP_MEMORY_LIMIT=256M
DB_MAX_CONNECTIONS=50
DB_BUFFER_POOL_SIZE=256M
EOF

echo "Building support triage Docker test image..."
docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" build --quiet

echo "Starting support triage Docker test stack..."
docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" up -d

echo "Waiting for Docker test stack..."
TRIES=0
while [ "$TRIES" -lt 36 ]; do
	# grep returns non-zero before the Health field appears; tolerate it under
	# pipefail so the poll loop keeps waiting instead of exiting the script
	DB_HEALTH=$(docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" ps --format json 2>/dev/null | grep -o '"Health":"[^"]*"' | head -1 | cut -d'"' -f4 || true)
	WEB_HEALTH=$(docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" ps --format json 2>/dev/null | grep -o '"Health":"[^"]*"' | tail -1 | cut -d'"' -f4 || true)

	if [ "$DB_HEALTH" = "healthy" ] && [ "$WEB_HEALTH" = "healthy" ]; then
		break
	fi

	sleep 5
	TRIES=$((TRIES + 1))
done

if [ "${DB_HEALTH:-}" != "healthy" ] || [ "${WEB_HEALTH:-}" != "healthy" ]; then
	docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" ps
	exit 1
fi

WEB_CONTAINER=$(docker compose -p "$COMPOSE_PROJECT" --env-file "$ENV_FILE" ps -q web)

"$SCRIPT_DIR/install_dev_stack.sh" "$WEB_CONTAINER"

docker exec "$WEB_CONTAINER" php -l /var/www/html/cacti/support.php
docker exec "$WEB_CONTAINER" php -l /var/www/html/cacti/tests/e2e/support_triage_probe.php
PROBE_OUTPUT=$(docker exec -e BASE_URL=http://localhost/cacti "$WEB_CONTAINER" php /var/www/html/cacti/tests/e2e/support_triage_probe.php)
echo "$PROBE_OUTPUT"
grep -q 'PASS support triage docker probe' <<<"$PROBE_OUTPUT"
