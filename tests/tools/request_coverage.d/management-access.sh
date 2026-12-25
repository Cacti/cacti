# dispatch: graphs.php data_sources.php lib/auth.php lib/template.php tests/fixtures/Core/ManagementAccessProbe.php
run_pest_probe tests/Unit/Security/Auth/ManagementAccessTest.php '^((graphs|data_sources|lib/auth|lib/template)\.php|tests/fixtures/Core/ManagementAccessProbe\.php|tests/Unit/Security/Auth/ManagementAccessTest\.php)$'
