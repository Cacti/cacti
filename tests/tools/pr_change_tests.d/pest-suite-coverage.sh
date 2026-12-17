if [[ -f tests/Fixtures/Core/PestSuiteCoverage.php && -x include/vendor/bin/pest ]]; then
	# Paths rather than --group=aggregate: Pest loads every file it is given
	# before it filters by group, and the probe only needs these.
	run_probe PestSuiteCoverage.php aggregate-suite tests/phpunit.xml tests/Unit/Ui/Aggregate tests/Unit/Security/SqlInjection/AggregateSequenceSqliTest.php
fi
