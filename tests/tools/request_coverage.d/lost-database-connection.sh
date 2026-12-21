# dispatch: lib/database.php lib/poller.php
run_php_probe tests/Fixtures/Core/LostDatabaseConnection.php '^(lib/(database|poller)\.php|tests/Fixtures/Core/LostDatabaseConnection\.php)$'
