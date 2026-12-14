<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Sends messages through the real mailer() and PHPMailer with an attachment
 * given either as raw image data, the way alert mail passes a rendered graph,
 * or as a file path, and checks each captured message. Image data contains NUL
 * bytes, for which PHP 8.6 file functions throw a ValueError.
 *
 *   php tests/fixtures/Core/MailerBinaryAttachment.php
 *
 * The capture script stands in for sendmail.  sendmail_path can only be set at
 * startup, so the fixture starts itself again with it when it is not set.
 */

if (PHP_SAPI !== 'cli') {
	exit;
}

$root    = dirname(__DIR__, 3);
$capture = __DIR__ . '/admin-alert-sendmail.sh';

if (ini_get('sendmail_path') !== $capture) {
	// Keep the coverage mode the changed-code gate starts the fixture with.
	$command = array(PHP_BINARY, '-d', 'sendmail_path=' . $capture, '-d', 'memory_limit=' . ini_get('memory_limit'));

	if (extension_loaded('xdebug')) {
		array_push($command, '-d', 'xdebug.mode=' . ini_get('xdebug.mode'));
	}

	$command[] = __FILE__;
	$process   = proc_open($command, array(1 => STDOUT, 2 => STDERR), $pipes);

	exit(is_resource($process) ? proc_close($process) : 1);
}

require $root . '/tests/Helpers/FixtureCoverage.php';
require $root . '/include/global_constants.php';
require $root . '/lib/functions.php';

$mailbox = tempnam(sys_get_temp_dir(), 'cacti-mailer-attachment-');
putenv('CACTI_ADMIN_ALERT_MAILBOX=' . $mailbox);

$cacti_locale = 'en-US';
$mail_methods = array('PHP mail', 'Sendmail', 'SMTP');
$config       = array(
	'is_web'               => false,
	'base_path'            => $root,
	'include_path'         => $root . '/include',
	'config_options_array' => array(
		'settings_how'            => 1,
		'settings_from_email'     => 'cacti@example.test',
		'settings_from_name'      => 'Cacti',
		'settings_smtp_timeout'   => 5,
		'settings_wordwrap'       => 76,
		'selective_debug'         => '',
		'client_timezone_support' => '',
		'log_destination'         => 0,
		'path_cactilog'           => '',
	),
);

// A PNG signature followed by bytes that include NUL, as any real image has.
$image = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";
$file  = tempnam(sys_get_temp_dir(), 'cacti-mailer-graph-');
file_put_contents($file, $image);

$cases = array(
	'named data'   => array('attachment' => $image, 'filename' => 'graph.png', 'mime_type' => 'image/png'),
	'unnamed data' => array('attachment' => $image, 'mime_type' => 'image/png'),
	'file path'    => array('attachment' => $file),
);

$sent = 0;

try {
	foreach ($cases as $label => $attachment) {
		foreach (array('<p>Alert</p>', '<p>Alert</p><GRAPH>') as $body) {
			file_put_contents($mailbox, '');

			$result  = mailer('cacti@example.test', 'ops@example.test', '', '', '', 'Alert', $body, 'Alert', array($attachment));
			$message = file_get_contents($mailbox);
			$case    = $label . (strpos($body, '<GRAPH>') !== false ? ', inline graph' : '');

			if ($result !== '') {
				throw new RuntimeException("$case: mailer() returned " . json_encode($result));
			}

			if (strpos($message, base64_encode($image)) === false) {
				throw new RuntimeException("$case: the attachment data is missing from the message");
			}

			if ($label === 'named data' && strpos($message, 'graph.png') === false) {
				throw new RuntimeException("$case: the attachment name is missing from the message");
			}

			if ($label === 'file path' && strpos($message, basename($file)) === false) {
				throw new RuntimeException("$case: the file name is missing from the message");
			}

			if (strpos($body, '<GRAPH>') !== false && !preg_match('/Content-ID: <(\d+_0@localhost)>/', $message, $cid)) {
				throw new RuntimeException("$case: the inline graph has no Content-ID");
			}

			if (strpos($body, '<GRAPH>') !== false) {
				preg_match('/Content-Type: text\/html[^\n]*\n(?:[^\n]+\n)*\r?\n([A-Za-z0-9+\/=\r\n]+)/', $message, $html);

				if (strpos(base64_decode($html[1] ?? ''), 'cid:' . $cid[1]) === false) {
					throw new RuntimeException("$case: the body does not refer to the inline graph");
				}
			}

			$sent++;
		}
	}
} finally {
	unlink($mailbox);
	unlink($file);
}

print json_encode(array('sent' => $sent)) . PHP_EOL;
