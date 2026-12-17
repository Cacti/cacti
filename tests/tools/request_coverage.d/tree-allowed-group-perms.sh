# dispatch: lib/auth.php
run_pest_probe tests/Unit/Security/Auth/TreeAllowedGroupPermsTest.php '^(lib/auth\.php|tests/Unit/Security/Auth/TreeAllowedGroupPermsTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
