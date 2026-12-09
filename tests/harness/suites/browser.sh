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

# Run Playwright against the tests/e2e browser fixture, then remove it.
#
#   browser.sh stack [playwright test arguments...]
#       start the docker-compose stack and test it through nginx
#   browser.sh themes [playwright test arguments...]
#       serve the checkout with the PHP built-in server for the theme specs
#
# Playwright runs in its own container inside the fixture's network
# namespace, so nothing is installed on the machine running the gate and
# nothing is published on a host port.

mode="${1:?stack or themes}"
shift

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/../../.." && pwd)"
E2E_DIR="$REPO_DIR/tests/e2e"
# Always this run's own fixture, so the cleanup below cannot reach another.
PROJECT="cacti_gate_browser_$$"
work="$(mktemp -d "${TMPDIR:-/tmp}/cacti-gate-browser.XXXXXX")"
DC=(docker compose -p "$PROJECT" -f docker-compose.yml -f "$work/isolate.yml")

cleanup() {
	if [ "$mode" = stack ]; then
		(cd "$E2E_DIR" && "${DC[@]}" down -v --remove-orphans >/dev/null 2>&1) || true
	else
		docker rm -f "$PROJECT" >/dev/null 2>&1 || true
	fi
	rm -rf "$work"
}
trap cleanup EXIT

version="$(python3 -c 'import json, sys; print(json.load(open(sys.argv[1]))["packages"]["node_modules/@playwright/test"]["version"])' "$E2E_DIR/package-lock.json")"

case "$mode" in
	stack)
		# The compose file names its containers and publishes a port; drop
		# both so two runs on one machine cannot collide.
		cat > "$work/isolate.yml" <<-'EOF'
		services:
		  mariadb:
		    container_name: !reset null
		  php:
		    container_name: !reset null
		  nginx:
		    container_name: !reset null
		    ports: !reset []
		EOF
		cd "$E2E_DIR"
		echo "[browser] building the stack as $PROJECT"
		if ! "${DC[@]}" up -d --build --wait; then
			"${DC[@]}" logs --no-color >&2 || true
			exit 1
		fi
		target="$("${DC[@]}" ps -q nginx)"
		base_url=http://127.0.0.1
		;;
	themes)
		# playwright.config.js reuses a server already listening on its port.
		docker run -d --name "$PROJECT" --volume "$REPO_DIR:/src:ro" --workdir /src \
			"php:${GATE_PHP_VERSION:-8.1}-cli" php -S 0.0.0.0:9088 -t /src >/dev/null
		target="$PROJECT"
		base_url=http://127.0.0.1:9088
		;;
	*)
		echo "[browser] unknown mode $mode" >&2
		exit 2
		;;
esac

echo "[browser] running Playwright $version"
docker run --rm \
	--network "container:$target" \
	--init --shm-size=1g \
	--env CI=1 \
	--env E2E_BASE_URL="$base_url" \
	--volume "$E2E_DIR:/src:ro" \
	"mcr.microsoft.com/playwright:v${version}-noble" \
	bash -c 'set -euo pipefail; mkdir /e2e; cd /src; tar --exclude=./node_modules --exclude=./test-results --exclude=./playwright-report -cf - . | tar -xf - -C /e2e; cd /e2e; npm ci --ignore-scripts --no-audit --no-fund; exec npx --no-install playwright test "$@"' bash "$@"
