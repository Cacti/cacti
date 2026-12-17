# dispatch: lib/api_automation.php
run_php_probe tests/Fixtures/Core/AutomationNetworkRangeLimit.php '^(lib/api_automation\.php|tests/Fixtures/Core/AutomationNetworkRangeLimit\.php)'
automation_rule_field_files='^((automation_graph_rules|automation_tree_rules)\.php|lib/api_automation\.php|tests/Fixtures/Core/AutomationRuleFieldMatrix\.php)$'
for mode in fields graph-sensitive graph-invalid tree-sensitive tree-invalid; do
	run_php_probe tests/Fixtures/Core/AutomationRuleFieldMatrix.php "$automation_rule_field_files" "$mode"
done
