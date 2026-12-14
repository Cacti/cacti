# dispatch: auth_2fa.php lib/auth.php lib/Auth/LdapLoginProvider.php
run_php_probe tests/fixtures/Core/AuthHardeningMatrix.php '^(auth_2fa\.php|lib/auth\.php|lib/Auth/(LocalAuthLoginProvider|SamlLoginProvider)\.php|tests/fixtures/(Core/AuthHardeningMatrix|AuthProviderHardeningProbe|AuthSecondFactorBootstrap|AuthSecondFactorProbe)\.php)'
run_php_probe tests/fixtures/Core/AuthPermissionScopeMatrix.php '^(lib/auth\.php|lib/Auth/LdapLoginProvider\.php|tests/fixtures/Core/AuthPermissionScopeMatrix\.php)$'
