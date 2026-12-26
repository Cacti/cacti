# dispatch: cli/poller_metrics.php lib/poller_metrics.php
# The test starts the script in child processes that keep Xdebug on while this run collects coverage.
run_pest_probe tests/Unit/Core/PollerObservabilityTest.php '^(cli/poller_metrics\.php|lib/poller_metrics\.php|tests/(Unit/Core/PollerObservabilityTest|fixtures/Core/PollerMetricsCli|Helpers/FakeMySQLPDO)\.php)$'
