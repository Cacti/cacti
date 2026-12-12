# dispatch: logout.php
basic_auth_logout_files='^(logout\.php|lib/(auth|functions)\.php|tests/fixtures/Core/BasicAuthLogoutProbe\.php)$'
for scenario in validate menu-basic menu-basic-off menu-builtin menu-guest logout-link logout-post logout-confirm logout-bare slo timeout; do
	run_php_probe tests/fixtures/Core/BasicAuthLogoutProbe.php "$basic_auth_logout_files" "$scenario" > /dev/null
done
