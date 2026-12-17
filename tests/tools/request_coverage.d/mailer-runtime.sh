# dispatch: lib/CactiCurlSmtpTransport.php lib/CactiMailer.php lib/CactiMailerTransport.php
run_php_probe tests/fixtures/Core/MailerRuntime.php '^(lib/(CactiCurlSmtpTransport|CactiMailer|CactiMailerTransport)\.php|tests/fixtures/Core/Mailer(Runtime|SmtpSink)\.php)$'
