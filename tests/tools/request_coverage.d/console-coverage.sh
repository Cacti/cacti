# dispatch: bin/cacti cli/add_device.php cli/rebuild_poller_cache.php lib/Console/Application.php tests/tools/run_console_coverage.sh
# The console component, bin/cacti and the scripts that use it are measured
# through every process the console suites start, including the scripts the
# integration tests run against the disposable MariaDB database.
console_files='^(bin/cacti|cli/(add_device|rebuild_poller_cache)\.php|poller\.php|lib/Console/|tests/(integration/Console/|Helpers/ConsoleProcessCoverage\.php|tools/run_console_coverage\.sh))'
CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" run_command_probe tests/tools/run_console_coverage.sh "$console_files"
