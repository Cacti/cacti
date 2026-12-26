# dispatch: lib/ping.php cli/add_device.php lib/functions.php
# These tests run the source in a child process, which the main Pest run does not measure.
run_pest_probe tests/Unit/Core/PingOptionTargetTest.php '^(lib/ping\.php|tests/(Unit/Core/PingOptionTargetTest|fixtures/Core/PingOptionTargetProbe)\.php)$'
run_pest_probe tests/Unit/Core/Cli/AddDeviceHostnameTest.php '^(cli/add_device\.php|lib/functions\.php|tests/(Unit/Core/Cli/AddDeviceHostnameTest|fixtures/Core/Cli/AddDeviceHostname)\.php)$'
