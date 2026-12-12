# dispatch: automation_graph_rules.php
automation_aggregate_report_files='^(automation_graph_rules\.php|aggregate_templates\.php|cli/(remove_graphs|add_graphs|apply_automation_rules)\.php|lib/clog_webapi\.php|tests/fixtures/Core/AutomationAggregateReportDefects\.php)$'
for mode in pages regex-valid regex-invalid add-graphs-value-regex add-graphs-exclude-regex apply-rules-regex clog-exclude-regex; do
	run_php_probe tests/fixtures/Core/AutomationAggregateReportDefects.php "$automation_aggregate_report_files" "$mode"
done
