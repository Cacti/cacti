if [[ -f tests/fixtures/Core/SitesControllerMatrix.php ]]; then
	run_probe SitesControllerMatrix.php SitesControllerMatrix
fi
if [[ -f tests/phpunit-sites.xml ]]; then
	# The Sites suite bootstrap does not load FixtureCoverage, so prepend it to record lib/Sites.
	CACTI_COVERAGE_FILE="$coverage_dir/sites-suite.json" "$php_binary" -d memory_limit=2G -d xdebug.mode=coverage -d auto_prepend_file=tests/Helpers/FixtureCoverage.php include/vendor/bin/pest --configuration=tests/phpunit-sites.xml
	php_coverage+=("$coverage_dir/sites-suite.json")
fi
