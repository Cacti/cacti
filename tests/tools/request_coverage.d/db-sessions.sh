# dispatch: include/session.php
run_php_probe tests/fixtures/Core/DbSessionWrite.php '^(include/session\.php|tests/fixtures/Core/DbSessionWrite\.php)$'
run_php_probe tests/fixtures/DbSessionCleanCoverage.php '^(include/session\.php|tests/fixtures/DbSessionCleanCoverage\.php)'
