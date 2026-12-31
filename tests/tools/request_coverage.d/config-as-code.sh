# dispatch: cli/config_as_code.php lib/config_as_code.php
# The test starts the script in child processes that keep Xdebug on while this run collects coverage.
run_pest_probe tests/Unit/Core/ConfigAsCodeTest.php '^(cli/config_as_code\.php|lib/config_as_code\.php|tests/(Unit/Core/ConfigAsCodeTest|fixtures/Core/ConfigAsCode(Bootstrap|Cli|Tables))\.php)$'
