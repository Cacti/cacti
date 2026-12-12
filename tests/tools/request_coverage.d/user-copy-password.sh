# dispatch: lib/auth.php cli/copy_user.php
run_pest_probe tests/Unit/Security/Auth/CopiedUserPasswordTest.php '^(lib/auth\.php|tests/Unit/Security/Auth/CopiedUserPasswordTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/CopyUserCliPasswordTest.php '^(cli/copy_user\.php|tests/Unit/Security/Auth/CopyUserCliPasswordTest\.php)$'
