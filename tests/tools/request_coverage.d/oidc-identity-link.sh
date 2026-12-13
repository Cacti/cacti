# dispatch: login_sso.php lib/Auth/OpenIdLoginProvider.php lib/Auth/AbstractLoginProvider.php
for mode in all conflict unlinkable; do
	run_php_probe tests/fixtures/Core/Auth/OidcIdentityLink.php '^(login_sso\.php|lib/Auth/(AbstractLoginProvider|OpenIdLoginProvider|LoginResult)\.php|tests/fixtures/Core/Auth/OidcIdentityLink\.php)$' "$mode"
done
# dispatch: lib/auth.php
# user_remove() also drops the account's OpenID Connect identity links.
run_php_probe tests/fixtures/UserAdministrationAuditCoverage.php '^lib/auth\.php$'
