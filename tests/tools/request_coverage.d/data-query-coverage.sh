# dispatch: poller_commands.php
# The data query tests load their production functions as source slices and
# need the disposable cacti_dq_test MariaDB database that the workflow provides.
data_query_files='^(lib/(api_device|data_query|poller)\.php|poller_commands\.php|tests/(Helpers/DataQueryHarness\.php|fixtures/Core/DataQuery[A-Za-z]*\.php|integration/DataQuery(Pattern|Reindex)Test\.php|phpunit-data-query-integration\.xml|tools/run_data_query_coverage\.sh))$'
run_command_probe tests/tools/run_data_query_coverage.sh "$data_query_files" "$CACTI_PR_COVERAGE_OUTPUT"
