if [[ -f tests/fixtures/Core/PestSuiteCoverage.php && -f tests/phpunit-aggregate-coverage.xml && -x include/vendor/bin/pest ]]; then
	run_probe PestSuiteCoverage.php aggregate-suite tests/phpunit-aggregate-coverage.xml
fi
