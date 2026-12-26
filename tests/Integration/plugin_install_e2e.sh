#!/usr/bin/env bash
# Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
#
# Installs a fixture plugin into a disposable Cacti container through the
# plugin service: load, install, upgrade, refusals and restore.
#
# usage: tests/Integration/plugin_install_e2e.sh
#
# Uses the repository's docker-compose.yml under its own project name and
# removes the containers and volumes afterwards.
set -euo pipefail

cd "$(dirname "$0")/../.."

project=cacti-plugin-e2e
compose=(docker compose -p "$project" -f docker-compose.yml)

# The web container writes include/config.php on first start; remove it
# afterwards only when this run created it.
created_config=0
[[ -e include/config.php ]] || created_config=1

cleanup() {
	"${compose[@]}" down -v --remove-orphans >/dev/null 2>&1 || true

	if (( created_config )); then
		rm -f include/config.php
	fi
}
trap cleanup EXIT

export WEB_PORT=${WEB_PORT:-18080} DB_PORT=${DB_PORT:-13306}

"${compose[@]}" up -d --build --wait

run() {
	"${compose[@]}" exec -T -u www-data web "$@"
}

# The installer wants a CLI php.ini, an fping binary (this test does no
# polling, so a stand-in is enough) and these paths writable by the web user.
"${compose[@]}" exec -T -w /var/www/html/cacti web sh -c '[ -x /usr/bin/fping ] || ln -s /bin/true /usr/bin/fping; cp -n /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini; mkdir -p plugins cache/boost cache/mibcache cache/realtime cache/spikekill && chown -R www-data:www-data plugins cache log resource scripts'
run php -q cli/install_cacti.php --accept-eula --install --force >/dev/null
run php tests/Fixtures/Integration/plugin_install_e2e.php
