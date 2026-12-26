# dispatch: cli/add_graphs.php scripts/query_akcp_airflow.php scripts/query_akcp_fourtwenty.php scripts/query_akcp_humidity.php scripts/ss_nimble_alletra_total.php
# These tests run a copy of the script in a child process, which credits its lines to the original.
run_pest_probe tests/Unit/Core/Cli/AddGraphsUnknownDeviceTest.php '^(cli/add_graphs\.php|tests/Unit/Core/Cli/AddGraphsUnknownDeviceTest\.php|tests/Helpers/ScratchScriptCoverage\.php)$'
run_pest_probe tests/Unit/Scripts/AkcpNimbleScriptValuesTest.php '^(scripts/(query_akcp_(airflow|fourtwenty|humidity)|ss_nimble_alletra_total)\.php|tests/Unit/Scripts/AkcpNimbleScriptValuesTest\.php|tests/Helpers/ScratchScriptCoverage\.php)$'
