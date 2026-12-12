# dispatch: lib/utility.php
run_php_probe tests/fixtures/Core/LibraryDataUpdates.php '^(lib/(functions|utility|data_query)\.php|tests/fixtures/Core/LibraryDataUpdates\.php)'
CACTI_PR_RAW_COVERAGE="$CACTI_PR_COVERAGE_OUTPUT" run_command_probe tests/tools/run_library_regressions.sh '^lib/(api_data_source|data_query|functions|html_form|ldap|plugins|poller|reports|utility)\.php$'
