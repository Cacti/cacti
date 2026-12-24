# dispatch: include/auth.php lib/auth.php lib/Auth/SecondFactorPolicy.php
second_factor_gate_files='^(include/auth\.php|lib/auth\.php|lib/Auth/SecondFactorPolicy\.php|tests/fixtures/Core/SecondFactorGateProbe\.php)$'
for scenario in current expired unenrolled json text ajax ajax-json; do
	run_php_probe tests/fixtures/Core/SecondFactorGateProbe.php "$second_factor_gate_files" "$scenario"
done
run_probe tests/e2e/auth-session-lifetime.sh '^(include/auth\.php|auth_(2fa|changepassword|resetpassword)\.php|lib/Auth/(SecondFactor|PasswordReset)Policy\.php|tests/(e2e/auth-session-lifetime\.sh|integration/AuthSessionLifetimeTest\.php))$' 18421
