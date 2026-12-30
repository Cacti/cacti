if [[ -f tests/phpunit-vdef.xml ]]; then
	# The VDEF suite bootstrap does not load FixtureCoverage, so prepend it to record lib/Vdef.
	CACTI_COVERAGE_FILE="$coverage_dir/vdef-suite.json" "$php_binary" -d memory_limit=2G -d xdebug.mode=coverage -d auto_prepend_file=tests/Helpers/FixtureCoverage.php include/vendor/bin/pest --configuration=tests/phpunit-vdef.xml
	php_coverage+=("$coverage_dir/vdef-suite.json")
fi
