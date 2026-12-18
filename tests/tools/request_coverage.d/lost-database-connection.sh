# dispatch: lib/database.php lib/poller.php
run_php_probe tests/fixtures/Core/LostDatabaseConnection.php '^(lib/(database|poller)\.php|tests/fixtures/Core/LostDatabaseConnection\.php)$'
