# dispatch: graphs.php data_sources.php lib/auth.php
run_pest_probe tests/Unit/Security/Auth/ManagementAccessTest.php '^((graphs|data_sources|lib/auth)\.php|tests/Unit/Security/Auth/ManagementAccessTest\.php)$'
