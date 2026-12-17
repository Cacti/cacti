#!/usr/bin/env bash
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# |                                                                         |
# | This program is distributed in the hope that it will be useful,         |
# | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
# | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
# | GNU General Public License for more details.                            |
# +-------------------------------------------------------------------------+
# | Cacti: The Complete RRDtool-based Graphing Solution                     |
# +-------------------------------------------------------------------------+
# | This code is designed, written, and maintained by the Cacti Group. See  |
# | about.php and/or the AUTHORS file for specific developer information.   |
# +-------------------------------------------------------------------------+
# | http://www.cacti.net/                                                   |
# +-------------------------------------------------------------------------+
#
# Install Cacti in the web container of the root docker-compose.yml stack.
#
# The stack loads cacti.sql, which is marked new_install, so every page
# redirects to install/ until the installer has run. The default admin account
# must also change its password at the first login, which would stop a probe
# on the change password page. Both are disposable test stacks.
#
# Usage: tests/e2e/install_dev_stack.sh <web-container>
set -euo pipefail

if [ "$#" -ne 1 ] || [ -z "$1" ]; then
	echo "usage: $0 <web-container>" >&2
	exit 2
fi

WEB_CONTAINER="$1"
LOG="$(mktemp)"
trap 'rm -f "$LOG"' EXIT

# Prepare the container as tests/e2e/installer_resilience_docker.sh does: the
# image has no fping, and the cache volume starts without the directories the
# installer requires to be writable.
docker exec "$WEB_CONTAINER" sh -c 'apt-get update -qq && apt-get install -y -qq fping' > "$LOG" 2>&1 || {
	tail -20 "$LOG" >&2
	echo "FAIL: could not install fping in the web container" >&2
	exit 1
}
docker exec "$WEB_CONTAINER" mkdir -p \
	/var/www/html/cacti/cache/boost \
	/var/www/html/cacti/cache/mibcache \
	/var/www/html/cacti/cache/realtime \
	/var/www/html/cacti/cache/spikekill
docker exec "$WEB_CONTAINER" touch /var/www/html/cacti/log/cacti.log
docker exec "$WEB_CONTAINER" chown -R www-data:www-data /var/www/html/cacti/cache /var/www/html/cacti/log

if ! docker exec "$WEB_CONTAINER" php /var/www/html/cacti/cli/install_cacti.php \
	--accept-eula \
	--install \
	--force \
	--path=php_binary:/usr/local/bin/php \
	--path=rrdtool:/usr/bin/rrdtool \
	--path=snmpwalk:/usr/bin/snmpwalk \
	--path=snmpget:/usr/bin/snmpget \
	--path=snmpbulkwalk:/usr/bin/snmpbulkwalk \
	--path=snmpgetnext:/usr/bin/snmpgetnext \
	--path=fping:/usr/bin/fping > "$LOG" 2>&1; then
	tail -40 "$LOG" >&2
	echo "FAIL: the Cacti installer did not complete" >&2
	exit 1
fi

docker exec -w /var/www/html/cacti "$WEB_CONTAINER" php -r '
	include "./include/cli_check.php";
	db_execute("UPDATE user_auth SET must_change_password = \"\" WHERE id = 1");
	if (db_fetch_cell("SELECT cacti FROM version") === "new_install") {
		fwrite(STDERR, "FAIL: the database is still marked new_install\n");
		exit(1);
	}
'
