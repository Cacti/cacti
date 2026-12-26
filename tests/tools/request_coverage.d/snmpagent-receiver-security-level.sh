# dispatch: lib/snmpagent.php
run_pest_probe tests/Unit/DataCollection/Snmp/SnmpAgentNotificationReceiverTest.php '^(lib/snmpagent\.php|tests/Unit/DataCollection/Snmp/SnmpAgentNotificationReceiverTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
