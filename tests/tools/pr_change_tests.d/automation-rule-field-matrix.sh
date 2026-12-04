if [[ -f tests/fixtures/Core/AutomationRuleFieldMatrix.php ]]; then
	for mode in fields graph-sensitive graph-invalid tree-sensitive tree-invalid; do
		run_probe AutomationRuleFieldMatrix.php "automation-rule-fields-$mode" "$mode"
	done
fi
