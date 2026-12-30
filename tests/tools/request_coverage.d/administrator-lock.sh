# dispatch: user_admin.php lib/auth.php
# The form and save handler run in a child process, whose lines only count here.
run_pest_probe tests/Unit/Security/Auth/AdministratorLockTest.php '^(user_admin\.php|lib/auth\.php|tests/Unit/Security/Auth/AdministratorLockTest\.php|tests/fixtures/Core/AdministratorLockProbe\.php)$'
