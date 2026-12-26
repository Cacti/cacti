# dispatch: auth_2fa.php lib/auth.php lib/Auth/LdapLoginProvider.php
run_php_probe tests/Fixtures/Core/AuthHardeningMatrix.php '^(auth_2fa\.php|lib/auth\.php|lib/Auth/(LocalAuthLoginProvider|SamlLoginProvider)\.php|tests/Fixtures/(Core/AuthHardeningMatrix|AuthProviderHardeningProbe|AuthSecondFactorBootstrap|AuthSecondFactorProbe)\.php)'
run_php_probe tests/Fixtures/Core/AuthPermissionScopeMatrix.php '^(lib/auth\.php|lib/Auth/LdapLoginProvider\.php|tests/Fixtures/Core/AuthPermissionScopeMatrix\.php)$'
