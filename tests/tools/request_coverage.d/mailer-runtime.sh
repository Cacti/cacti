# dispatch: lib/CactiCurlSmtpTransport.php lib/CactiMailer.php lib/CactiMailerTransport.php
run_php_probe tests/Fixtures/Core/MailerRuntime.php '^(lib/(CactiCurlSmtpTransport|CactiMailer|CactiMailerTransport)\.php|tests/Fixtures/Core/Mailer(Runtime|SmtpSink)\.php)$'
