# dispatch: auth_resetpassword.php user_admin.php lib/HtmlSanitizer/Sanitizer.php lib/functions.php
run_php_probe tests/Fixtures/Core/AccountEmailTemplates.php '^((auth_resetpassword|user_admin)\.php|lib/HtmlSanitizer/.*\.php|tests/Fixtures/Core/AccountEmailTemplates\.php)$'
run_php_probe tests/Fixtures/Core/MailerTextPart.php '^(lib/functions\.php|tests/Fixtures/Core/MailerTextPart\.php)$'
