# The console component, bin/cacti and the scripts that use it are measured
# through every process the console suites start, including the scripts the
# integration tests run against the disposable MariaDB database.
console_files='^(bin/cacti|cli/(add_device|rebuild_poller_cache)\.php|poller\.php|lib/Console/|tests/(Unit/Console/|Unit/Core/Cli/|Behaviour/Console/|integration/Console/|fixtures/Console/|Helpers/ConsoleProcessCoverage\.php|phpunit-cli-coverage\.xml|tools/run_console_coverage\.sh))'
if [[ -f tests/tools/run_console_coverage.sh ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq "$console_files"; then
	CACTI_TEST_PHP="$php_binary" bash tests/tools/run_console_coverage.sh "$coverage_dir/console"
	php_coverage+=("$coverage_dir"/console/*.json)
fi
