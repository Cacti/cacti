# The data query tests load their production functions as source slices and
# need the disposable cacti_dq_test MariaDB database that the workflow provides.
# They write request coverage, which the report verifies against each source.
data_query_files='^(lib/(api_device|data_query|poller)\.php|poller_commands\.php|tests/(Helpers/DataQueryHarness\.php|fixtures/Core/DataQuery[A-Za-z]*\.php|integration/DataQuery(Pattern|Reindex)Test\.php|phpunit-data-query-integration\.xml|tools/run_data_query_coverage\.sh))$'
if [[ -f tests/tools/run_data_query_coverage.sh ]] && git diff --name-only "$(git merge-base "$base_commit" HEAD)" HEAD | grep -Eq "$data_query_files"; then
	CACTI_TEST_PHP="$php_binary" bash tests/tools/run_data_query_coverage.sh "$coverage_dir/data-query"
	php_coverage+=("$coverage_dir"/data-query/*.json)
fi
