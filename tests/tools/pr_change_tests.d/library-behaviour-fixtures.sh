if [[ -f tests/fixtures/Core/LibraryHelpersCoverage.php ]]; then
	run_probe LibraryHelpersCoverage.php library-helpers-no-vendor no-vendor
fi
for fixture in LibraryHelpersCoverage AggregateLibraryCoverage SchedulerLibraryCoverage ExportLibraryCoverage ImportLibraryCoverage UtilityLibraryCoverage; do
	if [[ -f "tests/fixtures/Core/$fixture.php" ]]; then
		run_probe "$fixture.php" "$fixture"
	fi
done
