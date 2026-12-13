run_probe LibraryDataUpdates.php library-data-updates
if [[ -f tests/tools/run_library_regressions.sh ]]; then
	library_coverage="$coverage_dir/library-regressions"
	mkdir -p "$library_coverage"
	CACTI_LIBRARY_NATIVE_COVERAGE="$library_coverage" bash tests/tools/run_library_regressions.sh
	php_coverage+=("$library_coverage"/*.json)
fi
