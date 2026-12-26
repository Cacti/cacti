# dispatch: lib/database.php
# The probe loses a connection, so the reconnect path and its retry in db_execute_prepared() run.
run_php_probe tests/Fixtures/Core/DatabaseReconnect.php '^(lib/database\.php|tests/Fixtures/Core/DatabaseReconnect\.php)$'
