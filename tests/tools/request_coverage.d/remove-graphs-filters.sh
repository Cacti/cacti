# dispatch: cli/remove_graphs.php
# The test starts the script in child processes that keep Xdebug on while this run collects coverage.
run_pest_probe tests/Unit/Core/Cli/RemoveGraphsFiltersTest.php '^(cli/remove_graphs\.php|tests/fixtures/Core/RemoveGraphsFilters\.php|tests/Unit/Core/Cli/RemoveGraphsFiltersTest\.php)$'
