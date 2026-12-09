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
set -euo pipefail

# Start the tests/e2e stack, run Playwright against it, and remove the stack.
#
#   browser.sh [--fail-on-php-errors] [playwright test arguments...]
#
# Playwright runs in its own container inside the web container's network
# namespace, so the tests reach Cacti at 127.0.0.1 exactly as they do in the
# other workflows and nothing is installed on the machine running the gate.

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/../../.." && pwd)"
E2E_DIR="$REPO_DIR/tests/e2e"
# Always this run's own stack: an inherited project name or compose file would
# point the cleanup below at something else.
COMPOSE_PROJECT="cacti_gate_browser_$$"
export COMPOSE_FILE="${GATE_COMPOSE_FILE:-docker-compose.yml}"
# The stack has well-known fixture credentials, so publish it on loopback only.
export HOST_PORT="${HOST_PORT:-127.0.0.1:18095}"

check_log=0
if [ "${1:-}" = "--fail-on-php-errors" ]; then
	check_log=1
	shift
fi

work="$(mktemp -d "${TMPDIR:-/tmp}/cacti-gate-browser.XXXXXX")"
DC=(docker compose -p "$COMPOSE_PROJECT")

cleanup() {
	cd "$E2E_DIR"
	"${DC[@]}" down -v --remove-orphans >/dev/null 2>&1 || true
	rm -rf "$work"
}
trap cleanup EXIT

cd "$E2E_DIR"

echo "[browser] building the stack as $COMPOSE_PROJECT"
if ! "${DC[@]}" up -d --build --wait; then
	"${DC[@]}" logs --no-color >&2 || true
	exit 1
fi

web="$("${DC[@]}" ps -q cacti)"

# The crawl visits the pages the application itself registers for access
# control, so a new page is covered without editing the test.
# shellcheck disable=SC2016 # PHP variables, not shell ones
"${DC[@]}" exec -T cacti php -r '
	chdir("/var/www/html");
	require "include/cli_check.php";
	$pages = array_values(array_filter(array_keys($user_auth_realm_filenames), "is_file"));
	sort($pages);
	echo json_encode($pages);
' > "$work/pages.json"
test -s "$work/pages.json"

# The log does not exist until the application first writes to it.
"${DC[@]}" exec -T cacti sh -c 'touch /var/www/html/log/cacti.log && chown www-data:www-data /var/www/html/log/cacti.log'
log_start="$("${DC[@]}" exec -T cacti sh -c 'wc -c < /var/www/html/log/cacti.log' | tr -d '[:space:]')"
if ! [[ "$log_start" =~ ^[0-9]+$ ]]; then
	echo "[browser] could not measure the Cacti log" >&2
	exit 1
fi

version="$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["packages"]["node_modules/@playwright/test"]["version"])' "$E2E_DIR/package-lock.json")"

echo "[browser] running Playwright $version"
status=0
docker run --rm \
	--network "container:$web" \
	--init --shm-size=1g \
	--env CI=1 \
	--env CACTI_BASE_URL=http://127.0.0.1 \
	--env CACTI_CRAWL_PAGES=/gate/pages.json \
	--volume "$E2E_DIR:/src:ro" \
	--volume "$work:/gate:ro" \
	"mcr.microsoft.com/playwright:v${version}-noble" \
	bash -c 'set -euo pipefail; mkdir /e2e; cd /src; tar --exclude=./node_modules --exclude=./test-results --exclude=./playwright-report -cf - . | tar -xf - -C /e2e; cd /e2e; npm ci --ignore-scripts --no-audit --no-fund; exec npx --no-install playwright test "$@"' bash "$@" \
	|| status=$?

if [ "$check_log" -eq 1 ]; then
	# grep exits 0 on a match, 1 on none and above 1 when it could not read.
	found=0
	"${DC[@]}" exec -T cacti sh -c "tail -c +$((log_start + 1)) /var/www/html/log/cacti.log" > "$work/new.log"
	grep -E ' PHP [A-Za-z]' "$work/new.log" > "$work/php-errors.log" || found=$?
	if [ "$found" -eq 0 ]; then
		echo "[browser] PHP errors logged during the run:" >&2
		cat "$work/php-errors.log" >&2
		status=1
	elif [ "$found" -gt 1 ]; then
		echo "[browser] could not scan the Cacti log" >&2
		status=1
	fi
fi

exit "$status"
