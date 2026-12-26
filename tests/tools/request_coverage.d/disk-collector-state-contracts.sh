# dispatch: scripts/ss_net_snmp_disk_bytes.php scripts/ss_net_snmp_disk_io.php
run_php_probe tests/Fixtures/Core/DiskCollectorStateContracts.php '^(scripts/ss_net_snmp_disk_(bytes|io)\.php|tests/Fixtures/Core/DiskCollectorStateContracts\.php)'
