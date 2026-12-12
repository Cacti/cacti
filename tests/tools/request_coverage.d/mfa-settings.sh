# dispatch: lib/Auth/FreshAuthentication.php
mfa_files='^(lib/Auth/(FreshAuthentication|OpenIdLoginProvider|SamlLoginProvider)\.php|tests/(e2e/mfa-settings\.sh|fixtures/Mfa(ProviderRequest|SsoCallback)\.php))$'
mfa_http_files='^((auth_login|auth_profile|login_sso|lib/auth|lib/Auth/(LoginResult|FreshAuthentication|OpenIdLoginProvider|SamlLoginProvider))\.php|tests/(e2e/mfa-settings\.sh|integration/MfaSettingsChallengeTest\.php))$'
run_probe tests/e2e/mfa-settings.sh "$mfa_http_files" 18419
for provider in oidc saml; do
	for request in login challenge; do
		run_php_probe tests/fixtures/MfaProviderRequest.php "$mfa_files" "$provider" "$request"
	done
done
for mode in success wrong-account stale cancelled failed; do
	run_php_probe tests/fixtures/MfaSsoCallback.php "$mfa_files" "$mode"
done
run_php_probe tests/fixtures/SamlCallbackProbe.php "$mfa_files" success
