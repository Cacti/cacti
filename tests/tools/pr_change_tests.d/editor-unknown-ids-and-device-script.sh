for fixture in EditorUnknownIds HostExportCsv; do
	if [[ -f "tests/Fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
add_browser_spec snmp-set-recursion
