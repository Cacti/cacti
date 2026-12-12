# dispatch: lib/snmp.php
run_php_probe tests/fixtures/Core/SnmpWalkOidGuard.php '^(lib/(snmp|poller)\.php|tests/fixtures/Core/SnmpWalkOidGuard\.php)$' > /dev/null
