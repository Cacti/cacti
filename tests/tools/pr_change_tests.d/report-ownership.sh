if [[ -f tests/fixtures/Core/ReportOwnership.php ]]; then
	run_probe ReportOwnership.php report-ownership
	# Each form request ends its own process, so record it separately.
	for mode in parent item item-parent-mismatch read-other read-parent-mismatch read-report-other edit-other bulk-other bulk-own bulk-admin bulk-reportit-admin; do
		run_probe ReportOwnership.php "report-form-$mode" form "$mode"
	done
fi
