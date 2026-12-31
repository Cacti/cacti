# dispatch: login_sso.php
run_php_probe tests/fixtures/Core/Auth/SsoDispatch.php '^(login_sso\.php|tests/fixtures/Core/Auth/SsoDispatch\.php)$'
# dispatch: login_sso.php lib/Auth/OpenIdLoginProvider.php lib/Auth/AbstractLoginProvider.php
for mode in all conflict unlinkable disabled locked local provision provision-unlinkable provision-copy-failed provision-linked-race; do
	run_php_probe tests/fixtures/Core/Auth/OidcIdentityLink.php '^(login_sso\.php|lib/Auth/(AbstractLoginProvider|OpenIdLoginProvider|LoginResult)\.php|tests/fixtures/Core/Auth/OidcIdentityLink\.php)$' "$mode"
done
# dispatch: login_providers.php lib/Auth/OpenIdLoginProvider.php lib/Auth/AbstractLoginProvider.php
# Saving a provider logs a change to its Private Network setting.
run_php_probe tests/fixtures/Core/Auth/OidcProviderSave.php '^(login_providers\.php|lib/Auth/(AbstractLoginProvider|OpenIdLoginProvider|LoginProviderFactory)\.php|tests/fixtures/Core/Auth/OidcProviderSave\.php)$'
# dispatch: lib/auth.php
# user_remove() also drops the account's OpenID Connect identity links.
run_php_probe tests/fixtures/UserAdministrationAuditCoverage.php '^lib/auth\.php$'
