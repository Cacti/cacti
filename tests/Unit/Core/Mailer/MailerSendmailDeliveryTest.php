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
*/declare(strict_types = 1);

/*
 * mailer() hands a message to the configured transport. These tests send
 * through a stand-in sendmail program that stores what it is given, and read
 * back the recipients, headers and bodies that a mail client would see.
 */

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/include/global.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->config        = $config;
	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->mail_methods  = $GLOBALS['mail_methods'] ?? null;
	$this->directory     = sys_get_temp_dir() . '/cacti-mailer-delivery-' . bin2hex(random_bytes(6));

	mkdir($this->directory);

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

	$database_sessions[$this->connectionKey] = $db;
	$GLOBALS['mail_methods']                 = [0 => 'PHP Mail() Function', 1 => 'Sendmail', 2 => 'SMTP', 3 => 'OAuth 2'];

	$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI] ?? [], [
		'path_cactilog'            => $this->directory . '/cacti.log',
		'log_destination'          => 1,
		'log_verbosity'            => POLLER_VERBOSITY_LOW,
		'selective_debug'          => '',
		'selective_plugin_debug'   => '',
		'settings_how'             => '1',
		'settings_sendmail_path'   => $this->directory . '/sendmail',
		'settings_from_email'      => 'cacti@example.com',
		'settings_from_name'       => 'Cacti',
		'settings_wordwrap'        => '0',
		'settings_smtp_timeout'    => '1',
	]);

	// Stands in for the sendmail binary: stores the message it is given
	file_put_contents($this->directory . '/sendmail', "#!/bin/sh\ncat > '$this->directory/message'\n");
	chmod($this->directory . '/sendmail', 0755);
});

afterEach(function () {
	global $config, $database_sessions;

	$config                  = $this->config;
	$GLOBALS['mail_methods'] = $this->mail_methods;

	if ($this->previous === null) {
		unset($database_sessions[$this->connectionKey]);
	} else {
		$database_sessions[$this->connectionKey] = $this->previous;
	}

	array_map(unlink(...), glob($this->directory . '/*'));
	rmdir($this->directory);
});

// The stored message with line folding and encoded words removed from the header block
function mailer_delivery_header_block(string $directory) : string {
	$message = str_replace("\r\n", "\n", (string) file_get_contents($directory . '/message'));
	$header  = explode("\n\n", $message, 2)[0];

	return (string) preg_replace('/\n[ \t]+/', ' ', $header);
}

test('the sender, recipients and reply address appear in the headers', function () {
	$error = mailer(['cacti@example.com' => 'Cacti Server'], [['email' => 'ops@example.com', 'name' => 'Operations']],
		['cc@example.com'], ['bcc@example.com'], 'reply@example.com', 'Report', 'Body');

	$header = mailer_delivery_header_block($this->directory);

	expect($error)->toBe('')
		->and($header)->toContain('From: Cacti Server <cacti@example.com>')
		->and($header)->toContain('To: Operations <ops@example.com>')
		->and($header)->toContain('Cc: cc@example.com')
		->and($header)->toContain('Reply-To: reply@example.com')
		->and($header)->toContain('Subject: Report');
});

test('a blind copy is not named in the stored headers', function () {
	mailer('cacti@example.com', 'ops@example.com', null, 'hidden@example.com', null, 'Report', 'Body');

	expect(mailer_delivery_header_block($this->directory))->not->toContain('hidden@example.com');
});

test('several recipients in one string are all addressed', function () {
	mailer('cacti@example.com', 'a@example.com, b@example.com', subject: 'Report', body: 'Body');

	$header = mailer_delivery_header_block($this->directory);

	expect($header)->toContain('a@example.com')->toContain('b@example.com');
});

test('a malformed recipient is reported and nothing is sent', function () {
	$error = mailer('cacti@example.com', 'Ops <not an address@@>', subject: 'Report', body: 'Body');

	expect($error)->not->toBe('')
		->and(file_exists($this->directory . '/message'))->toBeFalse();
});

test('a name without an address is refused', function () {
	$error = mailer('cacti@example.com', [['', 'Only A Name']], subject: 'Report', body: 'Body');

	expect($error)->toContain('Bad email format, name but no address')
		->and(file_exists($this->directory . '/message'))->toBeFalse();
});

test('a line break in the subject cannot add a header', function () {
	mailer('cacti@example.com', 'ops@example.com', subject: "Report\r\nBcc: attacker@example.com", body: 'Body');

	expect(file_exists($this->directory . '/message'))->toBeTrue();

	$message = str_replace("\r\n", "\n", (string) file_get_contents($this->directory . '/message'));
	$header  = explode("\n\n", $message, 2)[0];

	expect($header)->not->toMatch('/^Bcc:/mi');
});

test('a line break in a recipient name cannot add a header', function () {
	$error = mailer('cacti@example.com', [['email' => 'ops@example.com', 'name' => "Ops\r\nBcc: attacker@example.com"]], subject: 'Report', body: 'Body');

	$message = str_replace("\r\n", "\n", (string) file_get_contents($this->directory . '/message'));

	expect($error)->toBe('')
		->and(explode("\n\n", $message, 2)[0])->not->toMatch('/^Bcc:/mi');
});

test('extra headers given by the caller are added to the message', function () {
	mailer('cacti@example.com', 'ops@example.com', subject: 'Report', body: 'Body', headers: ['X-Cacti-Source' => 'poller 2']);

	expect(mailer_delivery_header_block($this->directory))->toContain('X-Cacti-Source: poller 2');
});

test('a plain text message carries no HTML part', function () {
	mailer('cacti@example.com', 'ops@example.com', subject: 'Report', body: 'Plain words', html: false);

	$message = (string) file_get_contents($this->directory . '/message');

	expect($message)->toContain('Content-Type: text/plain')
		->not->toContain('Content-Type: text/html');
});

test('an HTML message carries a readable text alternative', function () {
	mailer('cacti@example.com', 'ops@example.com', subject: 'Report', body: '<p>Disk <b>full</b></p>', body_text: 'Disk full');

	$message = quoted_printable_decode((string) file_get_contents($this->directory . '/message'));

	expect($message)->toContain('Content-Type: text/plain')
		->toContain('Content-Type: text/html')
		->toContain('Disk full')
		->toContain('<p>Disk <b>full</b></p>');
});

test('an unusable delivery method is reported and nothing is sent', function () {
	global $config;

	$config[OPTIONS_CLI]['settings_sendmail_path'] = $this->directory . '/missing';

	$error = mailer('cacti@example.com', 'ops@example.com', subject: 'Report', body: 'Body');

	expect($error)->not->toBe('')
		->and(file_exists($this->directory . '/message'))->toBeFalse();
});
