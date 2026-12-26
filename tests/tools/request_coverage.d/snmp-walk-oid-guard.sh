# dispatch: lib/snmp.php
run_php_probe tests/Fixtures/Core/SnmpWalkOidGuard.php '^(lib/(snmp|poller)\.php|tests/Fixtures/Core/SnmpWalkOidGuard\.php)$' > /dev/null
