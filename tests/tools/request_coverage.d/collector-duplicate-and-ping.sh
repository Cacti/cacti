# dispatch: lib/ping.php
run_php_probe tests/fixtures/Core/CollectorDuplicateChecks.php '^(pollers\.php|lib/(functions|ping)\.php|tests/fixtures/Core/CollectorDuplicateChecks(Runtime)?\.php)$'
run_php_probe tests/fixtures/Core/PingZonedAddress.php '^(lib/ping\.php|tests/fixtures/Core/PingZonedAddress\.php)$'
run_php_probe tests/fixtures/Core/PingSocketFamily.php '^(lib/ping\.php|tests/fixtures/Core/PingSocketFamily\.php)$'
