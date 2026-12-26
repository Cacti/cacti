# dispatch: lib/ping.php
run_php_probe tests/Fixtures/Core/CollectorDuplicateChecks.php '^(pollers\.php|lib/(functions|ping)\.php|tests/Fixtures/Core/CollectorDuplicateChecks(Runtime)?\.php)$'
run_php_probe tests/Fixtures/Core/PingZonedAddress.php '^(lib/ping\.php|tests/Fixtures/Core/PingZonedAddress\.php)$'
run_php_probe tests/Fixtures/Core/PingSocketFamily.php '^(lib/ping\.php|tests/Fixtures/Core/PingSocketFamily\.php)$'
