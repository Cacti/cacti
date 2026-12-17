# dispatch: lib/ldap.php
run_pest_probe tests/Unit/Security/Ldap/LdapServerFailoverStateTest.php '^(lib/ldap\.php|tests/Unit/Security/Ldap/LdapServerFailoverStateTest\.php)$' -d "auto_prepend_file=$PWD/tests/Helpers/RequestCoverage.php"
