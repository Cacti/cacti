# dispatch: user_admin.php
# The account save scenarios use the disposable cacti_dq_test MariaDB database.
run_php_probe tests/Fixtures/UsersGroupsHardeningCoverage.php '^((auth_changepassword|auth_profile|user_admin|user_group_admin)\.php|tests/Fixtures/(UsersGroupsHardeningCoverage|UsersGroupsPageProbe|UserPasswordSessionProbe)\.php)$'
