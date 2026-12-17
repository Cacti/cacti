# dispatch: lib/functions.php lib/api_scheduler.php lib/ldap.php include/global_languages.php
run_php_probe tests/Fixtures/Core/CoreLibraryDefects.php '^(lib/(functions|api_scheduler|ldap)\.php|include/global_languages\.php|tests/Fixtures/Core/CoreLibraryDefects\.php)'
