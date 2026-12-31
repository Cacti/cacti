# dispatch: user_admin.php
run_pest_probe tests/Unit/Security/Auth/GuestSharedSettingsTest.php '^(user_admin\.php|tests/Unit/Security/Auth/GuestSharedSettingsTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
