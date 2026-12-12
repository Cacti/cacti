# The rate limiter library is covered by its own suites, run under a prepend
# file that records every process; its database tests use the MariaDB service.
if [[ -f tests/tools/run_rate_limiter_coverage.sh ]]; then
	rate_limiter_coverage="$coverage_dir/rate-limiter"
	CACTI_TEST_PHP="$php_binary" bash tests/tools/run_rate_limiter_coverage.sh "$rate_limiter_coverage"
	php_coverage+=("$rate_limiter_coverage"/*.json)
fi
