# dispatch: lib/functions.php lib/snmp.php
run_php_probe tests/fixtures/Core/SnmpSessionSetupFailure.php '^(lib/(functions|snmp)\.php|tests/fixtures/Core/SnmpSessionSetupFailure\.php)'
