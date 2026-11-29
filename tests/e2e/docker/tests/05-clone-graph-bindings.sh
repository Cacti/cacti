#!/usr/bin/env bash
# Exercise the release clone API against the disposable master database.
set -euo pipefail
cd "$(dirname "$0")/.."

master=(docker compose -f docker-compose.yml exec -T cacti-master)
"${master[@]}" php /var/www/html/cli/import_package.php --filename=/var/www/html/install/templates/Generic_SNMP_Device.xml.gz
"${master[@]}" env CACTI_E2E_GRAPH_CLONE=1 php /var/www/html/tests/e2e/docker/probes/clone_graph_bindings.php
