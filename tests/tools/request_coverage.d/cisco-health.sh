# dispatch: scripts/ss_cisco_health.php scripts/ss_memory_combined.php scripts/ss_temperature_slots.php
# dispatch: cli/setup_cisco_health_rules.php cli/cisco_health_rules.json
cisco_collectors='^(scripts/ss_(cisco_health|memory_combined|temperature_slots)\.php|tests/Helpers/Cisco(Combined_[a-z_]+|BinaryProcess|Fixture)\.php)$'
for cisco_case in memory temperature discovery shared_loader; do
	run_php_probe "tests/Helpers/CiscoCombined_$cisco_case.php" "$cisco_collectors"
done
for cisco_api in array string; do
	run_php_probe tests/Helpers/CiscoCombined_snmp_compat.php "$cisco_collectors" "$cisco_api"
done
run_php_probe tests/Helpers/CiscoBinaryProcess.php "$cisco_collectors"
cisco_rules='^(cli/(setup_cisco_health_rules\.php|cisco_health_rules\.json)|tests/Helpers/Cisco(RulesFixture|RulesBootstrap|Fixture)\.php)$'
# The Pest datasets verify expected nonzero exits as well as successful plans.
run_pest_probe tests/Unit/Scripts/CiscoCombinedTest.php "$cisco_rules"
run_pest_probe tests/Unit/Scripts/CiscoNumericTest.php "$cisco_collectors" -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
