# dispatch: cli/update_traffic_legends_max_peak.php
# The test also starts the script in child processes that keep Xdebug on while this run collects coverage.
run_pest_probe tests/Unit/Core/Cli/TrafficLegendMigrationTest.php '^(cli/update_traffic_legends_max_peak\.php|tests/fixtures/Core/TrafficLegendCommand\.php|tests/Unit/Core/Cli/TrafficLegendMigrationTest\.php)$'
