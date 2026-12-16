<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Coverage probe for the plain-text part that mailer() derives from an HTML
 * body: tags are removed and character references decoded, so a sanitised
 * account e-mail reads the same in a text-only client.
 *
 * The real mailer() sends through its sendmail transport to a stand-in that
 * stores the message in a temporary file.
 *
 *   php MailerTextPart.php
 */

$root = dirname(__DIR__, 3);

// Branch coverage of the mail libraries crashes Xdebug 3.5 inside the send, so
// only the file under test is recorded.
if (function_exists('xdebug_set_filter')) {
	xdebug_set_filter(XDEBUG_FILTER_CODE_COVERAGE, XDEBUG_PATH_INCLUDE, [$root . '/lib/functions.php']);
}

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/include/vendor/autoload.php';
require_once $root . '/include/global_constants.php';

define('CACTI_WEB', false);
define('CACTI_PATH_LIBRARY', $root . '/lib');

$work = sys_get_temp_dir() . '/cacti-mailer-text-' . bin2hex(random_bytes(6));

define('CACTI_PATH_LOG', $work);

require_once $root . '/lib/functions.php';

$spool    = $work . '/message.eml';
$sendmail = $work . '/sendmail';

mkdir($work, 0700);
file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($spool) . "\n");
chmod($sendmail, 0700);

$mail_methods        = [0 => 'PHP Mail() Function', 1 => 'Sendmail', 2 => 'SMTP', 3 => 'OAuth2'];
$config[OPTIONS_CLI] = [
	'settings_how'           => '1',
	'settings_sendmail_path' => $sendmail,
	'settings_from_email'    => 'cacti@example.org',
	'settings_from_name'     => 'Cacti',
	'settings_smtp_timeout'  => '5',
	'settings_wordwrap'      => '0',
	'log_verbosity'          => '0',
	'selective_debug'        => '',
	'selective_plugin_debug' => '',
	'log_destination'        => '0',
];

try {
	$error = mailer(['cacti@example.org', 'Cacti'], 'user@example.org', subject: 'Reset', body: '<p>Hello <b>o&apos;brien &amp; co</b></p><a href="https://cacti.example.org/x">reset</a>', html: true);

	if ($error !== '') {
		throw new RuntimeException('mailer() failed: ' . $error);
	}

	$message = (string) file_get_contents($spool);

	if (preg_match('/Content-Type: text\/plain; charset=utf-8\r?\nContent-Transfer-Encoding: quoted-printable\r?\n\r?\n(.*?)\r?\n--/s', $message, $part) !== 1) {
		throw new RuntimeException('The message has no plain-text part');
	}

	$text = quoted_printable_decode($part[1]);

	if (!str_contains($text, "Hello o'brien & co") || str_contains($text, '&amp;') || str_contains($text, '&apos;')) {
		throw new RuntimeException('The plain-text part kept character references: ' . $text);
	}
} finally {
	foreach ([$spool, $sendmail, $work . '/cacti.log'] as $file) {
		if (is_file($file)) {
			unlink($file);
		}
	}

	rmdir($work);
}

print "PASS: the plain-text part decodes character references\n";
