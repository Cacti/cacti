<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * mailer() accepts an attachment either as a file path or as the data itself.
 * Alert mail passes a rendered graph as raw PNG bytes, which contain NUL
 * bytes; PHP 8.6 file functions throw a ValueError for such a string instead
 * of returning false, so the message was never sent. These tests send through
 * the real mailer() and sendmail transport, with a capture script standing in
 * for sendmail.
 */

// A PNG signature followed by bytes that include NUL, as any real image has.
const MAILER_TEST_IMAGE = "\x89PNG\r\n\x1a\n\x00\x00\x00\x0dIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89";

beforeEach(function () {
	global $config, $mail_methods;

	$this->options = $config[OPTIONS_CLI] ?? null;
	$this->methods = $mail_methods ?? null;
	$mail_methods  = ['PHP Mail() Function', 'Sendmail', 'SMTP'];
	$this->work    = sys_get_temp_dir() . '/cacti-mailer-test-' . bin2hex(random_bytes(6));
	$this->capture = $this->work . '/message.eml';

	mkdir($this->work, 0700);

	$sendmail = $this->work . '/sendmail';
	file_put_contents($sendmail, "#!/bin/sh\ncat > " . escapeshellarg($this->capture) . "\n");
	chmod($sendmail, 0700);

	$config[OPTIONS_CLI] = [
		'settings_how'           => '1',
		'settings_sendmail_path' => $sendmail,
		'settings_from_email'    => 'cacti@example.com',
		'settings_from_name'     => 'Cacti',
		'settings_wordwrap'      => '76',
		'settings_smtp_timeout'  => '5',
	];

	$this->send = function (array $attachment, string $layout) : string {
		$body   = $layout === 'graph' ? '<p>Alert</p><GRAPH>' : '<p>Alert</p>';
		$result = mailer('cacti@example.com', 'ops@example.com', '', '', '', 'Alert', $body, 'Alert', [$attachment]);

		expect($result)->toBe('')
			->and(is_file($this->capture))->toBeTrue();

		return (string) file_get_contents($this->capture);
	};
});

afterEach(function () {
	global $config, $mail_methods;

	$config[OPTIONS_CLI] = $this->options;
	$mail_methods        = $this->methods;

	foreach (glob($this->work . '/*') as $file) {
		unlink($file);
	}

	rmdir($this->work);
});

dataset('attachment layouts', [
	'attached'     => [''],
	'inline graph' => ['graph'],
]);

test('binary image data with a file name is sent as the attachment', function (string $layout) {
	$message = ($this->send)(['attachment' => MAILER_TEST_IMAGE, 'filename' => 'graph.png', 'mime_type' => 'image/png'], $layout);

	expect($message)->toContain(base64_encode(MAILER_TEST_IMAGE))
		->and($message)->toContain('graph.png');
})->with('attachment layouts');

test('binary image data without a file name is sent as the attachment', function (string $layout) {
	$message = ($this->send)(['attachment' => MAILER_TEST_IMAGE, 'mime_type' => 'image/png'], $layout);

	expect($message)->toContain(base64_encode(MAILER_TEST_IMAGE));
})->with('attachment layouts');

test('a file path is still read from disk and attached under its name', function (string $layout) {
	$path = $this->work . '/graph.png';
	file_put_contents($path, MAILER_TEST_IMAGE);

	$message = ($this->send)(['attachment' => $path], $layout);

	expect($message)->toContain(base64_encode(MAILER_TEST_IMAGE))
		->and($message)->toContain('graph.png');
})->with('attachment layouts');

test('an inline graph is embedded with the Content-ID the body refers to', function () {
	$message = ($this->send)(['attachment' => MAILER_TEST_IMAGE, 'filename' => 'graph.png', 'mime_type' => 'image/png'], 'graph');

	expect($message)->toMatch('/Content-ID: <\d+_0@localhost>/')
		->and($message)->toMatch('/cid:\d+_0@localhost/')
		->and($message)->toContain('Content-Disposition: inline');
});
