# dispatch: auth_changepassword.php auth_resetpassword.php lib/Auth/PasswordResetPolicy.php
password_page_files='^(auth_(change|reset)password\.php|lib/Auth/PasswordResetPolicy\.php|tests/fixtures/Core/PasswordPageProbe\.php)$'
for scenario in reset-request reset-unknown reset-reused reset-empty reset-save reset-form identity-form change-save change-refused change-2fa change-form; do
	run_php_probe tests/fixtures/Core/PasswordPageProbe.php "$password_page_files" "$scenario"
done
