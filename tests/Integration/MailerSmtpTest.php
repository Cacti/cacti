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

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mime\Email;

require_once dirname(__DIR__) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 2) . '/lib/html_utility.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default, $mail_methods;

	$this->config     = $config;
	$this->methods    = $mail_methods;
	$this->key        = "$database_hostname:$database_port:$database_default";
	$this->previous   = $database_sessions[$this->key] ?? null;
	$this->directory  = sys_get_temp_dir() . '/cacti-smtp-' . bin2hex(random_bytes(6));
	mkdir($this->directory, 0700);

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, full_name TEXT, email_address TEXT)');
	$db->exec("INSERT INTO user_auth VALUES (1, 'Operator', 'sender@example.org')");

	$database_sessions[$this->key] = $db;
	$mail_methods                  = ['PHP Mail', 'Sendmail', 'SMTP', 'OAuth2'];
	$config[OPTIONS_CLI]           = [
		'path_cactilog'          => $this->directory . '/cacti.log',
		'log_destination'        => 1,
		'log_verbosity'          => POLLER_VERBOSITY_LOW,
		'selective_debug'        => '',
		'selective_plugin_debug' => '',
		'settings_how'           => '2',
		'settings_test_email'    => 'test@example.org',
		'settings_ping_mail'     => '1',
		'settings_from_email'    => 'cacti@example.org',
		'settings_from_name'     => 'Cacti',
		'settings_wordwrap'      => '0',
		'settings_smtp_host'     => '127.0.0.1',
		'settings_smtp_timeout'  => '2',
		'settings_smtp_secure'   => 'none',
		'settings_smtp_username' => '',
		'date'                   => '2026-01-31 12:00:00',
	];

	unset($config['smtp_transport']);

	$this->capture = function (string $mode, callable $send, ?string $cert = null) {
		global $config;

		$cmd = [PHP_BINARY, dirname(__DIR__) . '/Fixtures/Core/MailerSmtpSink.php', $mode];

		if ($cert !== null) {
			$cmd[] = $cert;
		}

		$process = proc_open($cmd, [1 => ['pipe', 'w']], $pipes);

		try {
			stream_set_timeout($pipes[1], 8);
			$port = (int) fgets($pipes[1]);
			expect($port)->toBeGreaterThan(0);
			$config[OPTIONS_CLI]['settings_smtp_port'] = (string) $port;

			$error   = $send($port);
			$capture = json_decode(stream_get_contents($pipes[1]), true, flags: JSON_THROW_ON_ERROR);

			return ['error' => $error] + $capture;
		} finally {
			fclose($pipes[1]);
			proc_terminate($process);
			proc_close($process);
		}
	};
});

afterEach(function () {
	global $config, $database_sessions, $mail_methods;

	$config       = $this->config;
	$mail_methods = $this->methods;

	if ($this->previous === null) {
		unset($database_sessions[$this->key]);
	} else {
		$database_sessions[$this->key] = $this->previous;
	}

	array_map(unlink(...), glob($this->directory . '/*'));
	rmdir($this->directory);
});

dataset('SMTP backends', ['symfony', 'curl']);

function use_smtp_backend(string $backend) : void {
	if ($backend === 'curl' && (!function_exists('curl_version') || !in_array('smtp', curl_version()['protocols'], true))) {
		// Depends on the backend the dataset passes in.
		test()->markTestSkipped('The optional SMTP protocol is unavailable in this PHP cURL build.');
	}

	$GLOBALS['config']['smtp_transport'] = $backend;
}

test('SMTP sends a report with private recipients, a file and two distinct inline graphs', function (string $backend) {
	use_smtp_backend($backend);
	$png1 = file_get_contents(dirname(__DIR__, 2) . '/images/accept.png');
	$png2 = file_get_contents(dirname(__DIR__, 2) . '/images/application_edit.png');
	$csv  = "device,bytes\r\n" . str_repeat("router,1000\r\n", 12000);
	$file = $this->directory . '/report.csv';
	file_put_contents($file, $csv);

	$parts = [
		['attachment' => $png1, 'filename' => 'a.png', 'mime_type' => 'image/png', 'local_graph_id' => 1, 'timespan' => 2, 'inline' => 'inline'],
		['attachment' => base64_encode($png2), 'filename' => 'b.png', 'mime_type' => 'image/png', 'local_graph_id' => 3, 'timespan' => 2, 'inline' => 'inline'],
		['attachment' => $file, 'filename' => 'report.csv', 'mime_type' => 'text/csv', 'inline' => 'attachment'],
	];

	$capture = ($this->capture)('accept', fn () => mailer('from@example.org', ['ops@example.org' => 'Operations'],
		'copy@example.org', 'hidden@example.org', 'reply@example.org', 'Report |date_time|',
		'<h1>Report</h1><GRAPH:1:2><GRAPH:3:2>', 'Report text', $parts, ['X-Test' => 'Report']));

	expect($capture['error'])->toBe('')
		->and($capture['sender'])->toBe('from@example.org')
		->and($capture['recipients'])->toBe(['ops@example.org', 'copy@example.org', 'hidden@example.org'])
		->and($capture['messages'])->toHaveCount(1);

	$message = $capture['messages'][0];
	$decoded = quoted_printable_decode($message);

	expect($message)->toContain('To: Operations <ops@example.org>', 'Cc: copy@example.org', 'Reply-To: reply@example.org', 'X-Test: Report')
		->not->toContain('hidden@example.org', 'Bcc:', '<GRAPH:', '|date_time|')
		->and($decoded)->toContain('Report text', '<h1>Report</h1>')
		->and(substr_count($message, 'Content-Disposition: inline'))->toBe(2)
		->and(substr_count($message, 'Content-Disposition: attachment'))->toBe(1);

	preg_match_all('/Content-ID: <([^>]+)>/', $message, $ids);
	expect(array_unique($ids[1]))->toHaveCount(2);

	foreach ($ids[1] as $cid) {
		expect($decoded)->toContain("src='cid:$cid'");
	}

	preg_match_all('/Content-Transfer-Encoding: base64.*?\r\n\r\n(.*?)\r\n--/s', $message, $data);

	expect(array_map(base64_decode(...), $data[1]))->toBe([$png1, $png2, $csv]);

	// Exercise the scheduled Reports caller with the same attachments and envelope.
	require_once dirname(__DIR__, 2) . '/lib/reports.php';

	$db = $GLOBALS['database_sessions'][$this->key];
	$db->exec('CREATE TABLE reports_queued (id INTEGER PRIMARY KEY, name TEXT, notification TEXT,
		request_type INTEGER, requested_by TEXT, requested_id INTEGER)');
	$db->exec('CREATE TABLE reports_log (id INTEGER PRIMARY KEY, name TEXT, source TEXT, source_id INTEGER,
		report_output_type TEXT, report_raw_data TEXT, report_raw_output TEXT, report_html_output TEXT,
		report_txt_output TEXT, report_attachments TEXT, send_type INTEGER, send_time TEXT, run_time REAL,
		sent_by TEXT, sent_id INTEGER, notification TEXT)');
	$notify = ['email' => ['from' => 'from@example.org', 'to_email' => 'ops@example.org',
		'cc_email'                   => 'copy@example.org', 'bcc_email' => 'hidden@example.org', 'reply_to' => 'reply@example.org']];
	$db->prepare("INSERT INTO reports_queued VALUES (1, 'Nightly', ?, 1, 'system', -1)")->execute([json_encode($notify)]);
	$scheduled = ($this->capture)('accept', function () use ($parts) {
		$raw  = [];
		$body = '<h1>Report</h1><GRAPH:1:2><GRAPH:3:2>';
		$text = 'Report text';
		$html = $body;
		reports_log_and_notify(1, time(), 'html', 'reports', 1, 'Nightly', $raw, $body, $html, $text, $parts, ['X-Test' => 'Report']);
	});
	expect($scheduled['sender'])->toBe($capture['sender'])
		->and($scheduled['recipients'])->toBe($capture['recipients'])
		->and($scheduled['messages'])->toHaveCount(1)
		->and($scheduled['messages'][0])->toContain('Subject: Nightly', 'X-Test: Report')
		->not->toContain('hidden@example.org', 'Bcc:', '<GRAPH:')
		->and($db->query('SELECT name FROM reports_log')->fetchColumn())->toBe('Nightly');

	preg_match_all('/Content-Transfer-Encoding: base64.*?\r\n\r\n(.*?)\r\n--/s', $scheduled['messages'][0], $data);
	expect(array_map(base64_decode(...), $data[1]))->toBe([$png1, $png2, $csv]);
})->with('SMTP backends');

test('Test Mail and account notifications use their configured sender and the plugin API still accepts positional and named arguments', function (string $backend) {
	use_smtp_backend($backend);
	$testMail = ($this->capture)('accept', function () {
		ob_start();

		try {
			email_test();

			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	});

	expect($testMail['error'])->toContain('Success!')
		->and($testMail['recipients'])->toBe(['test@example.org'])
		->and($testMail['messages'][0])->toContain('Subject: Cacti Test Message');

	$account = ($this->capture)('accept', fn () => send_mail('user@example.org', null, 'Account', '<b>Created</b>', [], [], true));
	expect($account['error'])->toBe('')
		->and($account['sender'])->toBe('cacti@example.org')
		->and($account['messages'][0])->toContain('text/plain', 'text/html', '<b>Created</b>');

	$alert = ($this->capture)('accept', fn () => mailer('sender@example.org', 'ops@example.org', '', '', '', 'Alert', '', "Offline\n.Level 2", html: false));
	expect($alert['error'])->toBe('')
		->and($alert['messages'][0])->toContain("Offline\r\n.Level 2")->not->toContain('text/html');

	$named = ($this->capture)('accept', fn () => send_mail(to: 'user@example.org', from: 'sender@example.org', subject: 'Notice', body: 'Hello'));
	expect($named['error'])->toBe('')
		->and($named['messages'][0])->toContain('From: Operator <sender@example.org>', 'Hello');
})->with('SMTP backends');

test('a failed SMTP transaction distinguishes rejection from uncertain delivery', function (string $backend) {
	use_smtp_backend($backend);
	$send = fn () => send_mail('one@example.org,two@example.org', subject: 'Alert', body: 'Message');

	$refusal = ($this->capture)('refuse', $send);
	expect($refusal['error'])->toContain('550')
		->and($refusal['messages'])->toBeEmpty();

	$reject = ($this->capture)('reject', $send);
	expect($reject['error'])->toContain('554')->not->toContain('uncertain')
		->and($reject['messages'])->toHaveCount(1);

	$lost = ($this->capture)('disconnect', $send);
	expect($lost['error'])->toContain('uncertain')
		->and($lost['messages'])->toHaveCount(1);

	unset($GLOBALS['config']['smtp_transport']);
	$rollback = ($this->capture)('accept', $send);
	expect($rollback['error'])->toBe('')->and($rollback['messages'])->toHaveCount(1);
})->with('SMTP backends');

test('required STARTTLS fails before credentials or recipients if it is unavailable', function (string $backend) {
	use_smtp_backend($backend);
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_secure']   = 'tls';
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_username'] = 'sender@example.org';
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_password'] = bin2hex(random_bytes(16));
	$result                                                   = ($this->capture)('accept', fn () => send_mail('one@example.org', subject: 'Alert', body: 'Message'));
	expect($result['error'])->not->toBe('')
		->and($result['auth'])->toBe('')
		->and($result['recipients'])->toBeEmpty()
		->and($result['messages'])->toBeEmpty();
})->with('SMTP backends');

test('explicitly disabled TLS does not start a handshake when offered', function (string $backend) {
	use_smtp_backend($backend);
	$result = ($this->capture)('tls', fn () => send_mail('one@example.org', subject: 'Alert', body: 'Message'));

	expect($result['error'])->toBe('')->and($result['tls'])->toBeFalse()
		->and($result['messages'])->toHaveCount(1);
})->with('SMTP backends');

test('SMTP authentication uses the configured method', function (string $backend) {
	use_smtp_backend($backend);
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_username'] = 'sender@example.org';
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_password'] = bin2hex(random_bytes(16));
	$result                                                   = ($this->capture)('accept', fn () => send_mail('one@example.org', subject: 'Alert', body: 'Message'));

	expect($result['error'])->toBe('')->and($result['auth'])->toBe('PLAIN');
})->with('SMTP backends');

test('SMTP uses XOAUTH2 without a password fallback', function (string $backend) {
	use_smtp_backend($backend);
	require_once CACTI_PATH_LIBRARY . '/CactiMailerTransport.php';
	require_once CACTI_PATH_LIBRARY . '/CactiCurlSmtpTransport.php';

	$result = ($this->capture)('accept', function ($port) use ($backend) {
		$token = bin2hex(random_bytes(16));

		if ($backend === 'curl') {
			$transport = new CactiCurlSmtpTransport('127.0.0.1', $port, 'none', 2, 'sender@example.org', $token, true);
			expect((string) $transport)->toBe('cacti+curl');
		} else {
			$transport = mailer_build_esmtp_transport('127.0.0.1', $port, 'none', [new XOAuth2Authenticator()]);
			$transport->setUsername('sender@example.org');
			$transport->setPassword($token);
		}

		$mail      = (new Email())->from('sender@example.org')->to('test@example.org')->text('Authenticated');
		(new Mailer($transport))->send($mail);

		return '';
	});

	expect($result['auth'])->toBe('XOAUTH2')
		->and($result['messages'])->toHaveCount(1);
})->with('SMTP backends');

test('SMTP timeout after DATA returns an uncertain handoff', function (string $backend) {
	use_smtp_backend($backend);
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_timeout'] = 1;
	$result                                                  = ($this->capture)('timeout', fn () => send_mail('one@example.org', subject: 'Alert', body: 'Message'));
	expect($result['error'])->toContain('uncertain')
		->and($result['messages'])->toHaveCount(1);
})->with('SMTP backends');

test('SMTP delivers over required STARTTLS and implicit TLS with a trusted loopback certificate', function (string $backend) {
	use_smtp_backend($backend);
	$ca      = $this->directory . '/ca.pem';
	$server  = $this->directory . '/server.pem';
	$options = $this->directory . '/openssl.cnf';
	file_put_contents($options, "[req]\ndistinguished_name=dn\n[dn]\n[extensions]\nsubjectAltName=IP:127.0.0.1\n");
	$key  = openssl_pkey_new(['private_key_bits' => 2048]);
	$csr  = openssl_csr_new(['commonName' => '127.0.0.1'], $key, ['digest_alg' => 'sha256']);
	$cert = openssl_csr_sign($csr, null, $key, 1, ['config' => $options, 'x509_extensions' => 'extensions', 'digest_alg' => 'sha256']);
	openssl_x509_export_to_file($cert, $ca);
	openssl_pkey_export($key, $pem);
	file_put_contents($server, file_get_contents($ca) . $pem);

	// curl.cainfo is a system directive. Limit trust in the disposable CA to this PHP process.
	$send = function () use ($ca, $backend) {
		global $config;

		$script = <<<'CLIENT'
			require 'tests/bootstrap-unit.php';
			require 'tests/Helpers/FakeMySQLPDO.php';
			$database_sessions["$database_hostname:$database_port:$database_default"] = $db = new FakeMySQLPDO();
			$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
			$mail_methods = ['PHP Mail', 'Sendmail', 'SMTP', 'OAuth2'];
			$config[OPTIONS_CLI] = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);
			$config['smtp_transport'] = $argv[2];
			print mailer('sender@example.org', 'one@example.org', subject: 'Report', body: 'Hello');
			CLIENT;

		$cmd = [PHP_BINARY, '-d', 'curl.cainfo=' . $ca, '-d', 'openssl.cafile=' . $ca, '-r', $script,
			json_encode($config[OPTIONS_CLI], JSON_THROW_ON_ERROR), $backend];
		$process = proc_open($cmd, [1 => ['pipe', 'w']], $pipes, dirname(__DIR__, 2));
		$result  = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		expect(proc_close($process))->toBe(0);

		return $result;
	};

	foreach (['tls', 'ssl'] as $mode) {
		$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_secure'] = $mode;
		$result                                                 = ($this->capture)($mode, $send, $server);

		expect($result['tls'])->toBeTrue()
			->and($result['error'])->toBe('')
			->and($result['recipients'])->toBe(['one@example.org'])
			->and($result['messages'])->toHaveCount(1);
	}
})->with('SMTP backends');

test('bad message input and missing OAuth2 settings fail before SMTP', function (string $backend) {
	global $config;

	use_smtp_backend($backend);
	$config[OPTIONS_CLI]['settings_smtp_port'] = '1';

	expect(mailer('from@example.org', [['email' => 'a@@example.org']]))->toContain('Bad email format')
		->and(mailer('from@example.org', []))->toContain('No recipient')
		->and(mailer('from@example.org', 'a@example.org', attachments: [['filename' => [123], 'attachment' => "file\0"]]))->toContain('Error attaching file');

	$config[OPTIONS_CLI]['settings_how']                  = '3';
	$config[OPTIONS_CLI]['settings_oauth2_host']          = '127.0.0.1';
	$config[OPTIONS_CLI]['settings_oauth2_port']          = '1';
	$config[OPTIONS_CLI]['settings_oauth2_secure']        = 'tls';
	$config[OPTIONS_CLI]['settings_oauth2_provider']      = 'unknown';
	$config[OPTIONS_CLI]['settings_oauth2_refresh_token'] = '';

	expect(send_mail('one@example.org'))->toContain('No OAuth2 refresh token');

	$config[OPTIONS_CLI]['settings_oauth2_refresh_token'] = bin2hex(random_bytes(16));
	expect(send_mail('one@example.org'))->toContain('Unsupported OAuth2 provider');
})->with('SMTP backends');

test('a bad experimental SMTP endpoint returns an error without a transport fallback', function () {
	use_smtp_backend('curl');
	$GLOBALS['config'][OPTIONS_CLI]['settings_smtp_host'] = 'mail.example.org/path';
	expect(send_mail('one@example.org', subject: 'Alert', body: 'Hello'))->toContain('Invalid SMTP host');
});

test('empty and scalar attachments preserve sender fallback, graph disposition and substitutions', function (string $backend) {
	global $config;

	use_smtp_backend($backend);
	$csv    = "router,12\n";
	$file   = $this->directory . '/table.csv';
	file_put_contents($file, $csv);

	$delivery = ($this->capture)('accept', fn () => mailer('', '', bcc: 'blind@example.org', subject: 'Usage',
		body: '<SUBJECT> Report<GRAPH>', attachments: [[], ['inline' => 'attachment', 'attachment' => $file, 'filename' => 'table.csv']], expandIds: true));

	expect($delivery['error'])->toBe('')
		->and($delivery['sender'])->toBe('cacti@example.org')
		->and($delivery['recipients'])->toBe(['blind@example.org'])
		->and($delivery['messages'][0])->toContain('Content-Disposition: attachment', 'Usage Report', base64_encode($csv))
		->not->toContain('<GRAPH>', 'cid:', 'blind@example.org', 'Bcc:');

	$config[OPTIONS_CLI]['settings_from_email'] = '';
	$config[OPTIONS_CLI]['settings_from_name']  = '';
	$delivery                                   = ($this->capture)('accept', fn () => mailer([], ['one@example.org'], subject: 'Usage', body: '<GRAPH>', attachments: $file));

	expect($delivery['error'])->toBe('')
		->and($delivery['sender'])->toBe('Cacti@' . ($_SERVER['HOSTNAME'] ?? 'cacti.net'))
		->and(quoted_printable_decode($delivery['messages'][0]))->toContain("src='cid:", 'Content-Disposition: inline');

	chmod($file, 0000);

	if (!is_readable($file)) {
		expect(mailer('', 'one@example.org', attachments: $file))->toContain('Error attaching file', $file);
	}
})->with('SMTP backends');
