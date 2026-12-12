# dispatch: lib/RateLimiter/RateLimiter.php tests/Unit/RateLimiter/RateLimiterTest.php tests/tools/run_rate_limiter_coverage.sh
rate_limiter_files='^(lib/RateLimiter/|tests/(Unit/RateLimiter/|Behaviour/RateLimiter/|Helpers/RateLimiter/|integration/RateLimiterDatabaseStorageTest\.php|phpunit-rate-limiter\.xml|tools/run_rate_limiter_coverage\.sh))'
CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" run_command_probe tests/tools/run_rate_limiter_coverage.sh "$rate_limiter_files"
