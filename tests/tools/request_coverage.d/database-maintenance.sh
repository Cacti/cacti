# dispatch: cli/analyze_database.php cli/repair_database.php cli/audit_database.php lib/cli_flags.php
run_pest_probe tests/Unit/Core/Cli/DatabaseCliFlagsTest.php '^(cli/(analyze|repair)_database\.php|lib/cli_flags\.php|tests/(Unit/Core/Cli/DatabaseCliFlagsTest|Fixtures/Core/DatabaseCliFlags)\.php)$'
run_pest_probe tests/Unit/Core/Cli/DatabaseMaintenanceTest.php '^(cli/(audit|repair)_database\.php|tests/(Unit/Core/Cli/DatabaseMaintenanceTest|Fixtures/Core/DatabaseMaintenance)\.php)$'
