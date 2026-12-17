# dispatch: include/session.php
run_php_probe tests/Fixtures/Core/DbSessionWrite.php '^(include/session\.php|tests/Fixtures/Core/DbSessionWrite\.php)$'
run_php_probe tests/Fixtures/DbSessionCleanCoverage.php '^(include/session\.php|tests/Fixtures/DbSessionCleanCoverage\.php)'
