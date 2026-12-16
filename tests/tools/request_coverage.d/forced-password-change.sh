# dispatch: include/auth.php lib/auth.php
forced_password_change_files='^(include/auth\.php|lib/auth\.php|tests/fixtures/Core/ForcedPasswordChangeProbe\.php)$'
for scenario in restored withdrawn guest json text ajax ajax-json blocked; do
	run_php_probe tests/fixtures/Core/ForcedPasswordChangeProbe.php "$forced_password_change_files" "$scenario"
done
