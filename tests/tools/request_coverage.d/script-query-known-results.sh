# dispatch: scripts/ss_apache_stats.php scripts/ss_fortigate_virus.php scripts/ss_nimble_alletra_volumes.php scripts/ss_fping.php scripts/ss_netsnmp_lmsensors.php scripts/aruba_instant_wlan_client.php scripts/query_akcp_temperature.php scripts/ss_aruba_oscx_6x00.php scripts/ss_mikrotik_snmpget.php
for query_mode in known aruba akcp lmsensors get; do
	run_php_probe tests/fixtures/Core/ScriptQueryKnownResults.php '^(scripts/(ss_(apache_stats|fortigate_virus|nimble_alletra_volumes|fping|netsnmp_lmsensors|aruba_oscx_6x00|mikrotik_snmpget)|aruba_instant_wlan_client|query_akcp_temperature)\.php|tests/fixtures/Core/ScriptQueryKnownResults\.php)' "$query_mode"
done
