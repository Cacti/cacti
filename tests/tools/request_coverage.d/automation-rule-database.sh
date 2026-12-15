# dispatch: lib/api_automation.php
# Uses the disposable cacti_dq_test MariaDB database that the workflow provides.
for mode in cli web; do
	run_php_probe tests/fixtures/Core/AutomationRuleDatabase.php '^(lib/api_automation\.php|tests/fixtures/Core/AutomationRuleDatabase\.php)$' "$mode"
done
