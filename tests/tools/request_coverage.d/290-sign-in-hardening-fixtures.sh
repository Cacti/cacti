# dispatch: auth_profile.php lib/ldap.php
# These fixtures also run under Pest; the request coverage helper they load
# credits the lines they run in a child process to the real files.
run_php_probe tests/Fixtures/MfaConfirmationThrottleProbe.php '^(auth_profile\.php|tests/Fixtures/MfaConfirmationThrottleProbe\.php)$'
run_php_probe tests/Fixtures/LdapGroupRequireProbe.php '^(lib/ldap\.php|tests/Fixtures/LdapGroupRequireProbe\.php)$'
