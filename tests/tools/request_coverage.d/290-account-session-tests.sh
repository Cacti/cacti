# dispatch: user_admin.php user_log.php user_group_admin.php managers.php lib/auth.php
# These tests also run under Pest; the request coverage helper they load
# credits the lines they run from a source slice to the real files.
run_pest_probe tests/Unit/Security/Auth/UserSaveRevocationTest.php '^(user_admin\.php|tests/Unit/Security/Auth/UserSaveRevocationTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/UserCopyAccountStateTest.php '^(lib/auth\.php|tests/Unit/Security/Auth/UserCopyAccountStateTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/UserRealmDropdownTest.php '^(lib/(auth|html)\.php|tests/Unit/Security/Auth/UserRealmDropdownTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/GroupRefusedSaveTest.php '^(user_group_admin\.php|tests/Unit/Security/Auth/GroupRefusedSaveTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/ManagerRefusedSaveTest.php '^(managers\.php|tests/Unit/Security/Auth/ManagerRefusedSaveTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/UserEditRealmFieldsTest.php '^(user_admin\.php|tests/Unit/Security/Auth/UserEditRealmFieldsTest\.php)$'
run_pest_probe tests/Unit/Security/Auth/UserLogRealmTest.php '^(user_log\.php|tests/Unit/Security/Auth/UserLogRealmTest\.php)$'
