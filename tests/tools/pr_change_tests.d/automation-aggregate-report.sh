if [[ -f tests/fixtures/Core/AutomationAggregateReportDefects.php ]]; then
	for mode in pages regex-valid regex-invalid add-graphs-value-regex add-graphs-exclude-regex apply-rules-regex clog-exclude-regex; do
		run_probe AutomationAggregateReportDefects.php "automation-aggregate-report-defects-$mode" "$mode"
	done
fi
