<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/html_utility.php';

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->config        = $config;
	$this->connectionKey = "$database_hostname:$database_port:$database_default";
	$this->previous      = $database_sessions[$this->connectionKey] ?? null;
	$this->mail_methods  = $GLOBALS['mail_methods'] ?? null;
	$this->directory     = sys_get_temp_dir() . '/cacti-mail-' . bin2hex(random_bytes(6));

	mkdir($this->directory);

	$db = new FakeMySQLPDO();
	$db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, full_name TEXT, email_address TEXT)');
	$db->exec("INSERT INTO user_auth VALUES (1, 'Jane Doe', 'jane@example.com')");

	$database_sessions[$this->connectionKey] = $db;
	$GLOBALS['mail_methods']                 = [0 => 'PHP Mail() Function', 1 => 'Sendmail', 2 => 'SMTP', 3 => 'OAuth 2'];

	$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI] ?? [], [
		'path_cactilog'                 => $this->directory . '/cacti.log',
		'log_destination'               => 1,
		'log_verbosity'                 => POLLER_VERBOSITY_LOW,
		'selective_debug'               => '',
		'selective_plugin_debug'        => '',
		'settings_how'                  => '1',
		'settings_sendmail_path'        => $this->directory . '/sendmail',
		'settings_from_email'           => 'cacti@example.com',
		'settings_from_name'            => 'Cacti',
		'settings_test_email'           => 'ops@example.com',
		'settings_wordwrap'             => '0',
		'settings_smtp_host'            => 'mail.invalid',
		'settings_smtp_port'            => '25',
		'settings_smtp_timeout'         => '1',
		'settings_smtp_secure'          => 'none',
		'settings_ping_mail'            => '1',
		'settings_oauth2_refresh_token' => '',
		'admin_user'                    => '1',
		'notify_admin'                  => 'on',
	]);

	// Stands in for the sendmail binary: stores the message, or fails when told to
	file_put_contents($this->directory . '/sendmail', "#!/bin/sh\ncat > '$this->directory/message'\n[ ! -f '$this->directory/fail' ] || { cat '$this->directory/fail' >&2; exit 1; }\n");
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

function mail_test_page() : string {
	ob_start();

	try {
		email_test();
	} finally {
		$page = ob_get_clean();
	}

	return $page;
}

// The decoded plain-text and HTML parts of the stored message
function mail_settings_parts(string $file) : array {
	$parts = [];

	foreach (['plain', 'html'] as $type) {
		preg_match('~Content-Type: text/' . $type . '; charset=utf-8\r?\nContent-Transfer-Encoding: quoted-printable\r?\n\r?\n(.*?)\r?\n--~s', file_get_contents($file), $match);
		$parts[] = str_replace("\r\n", "\n", quoted_printable_decode($match[1] ?? ''));
	}

	return $parts;
}

test('the test page shows the stored mail settings as text', function () {
	global $config;

	$config[OPTIONS_CLI] = array_replace($config[OPTIONS_CLI], [
		'settings_how'           => '2',
		'settings_ping_mail'     => '0',
		'settings_smtp_host'     => 'mail<i>.invalid',
		'settings_smtp_username' => 'user<i>',
		'settings_smtp_password' => 'unused',
	]);

	$page = mail_test_page();

	expect($page)->toContain('SMTP error', 'mail&lt;i&gt;.invalid', 'Message Not Sent')
		->not->toContain('mail<i>');

	$config[OPTIONS_CLI]['settings_ping_mail'] = '1';
	$page                                      = mail_test_page();

	expect($page)->toContain('mail&lt;i&gt;.invalid', 'user&lt;i&gt;')
		->not->toContain('mail<i>', 'user<i>');
});

test('the test page shows the sendmail path as text and closes its tables', function () {
	global $config;

	$config[OPTIONS_CLI]['settings_sendmail_path'] = $this->directory . '/sendmail #<i>';

	$page = mail_test_page();

	expect($page)->toContain('/sendmail #&lt;i&gt;', 'Success!')->not->toContain('#<i>');
	expect(substr_count($page, '<tr>'))->toBe(substr_count($page, '</tr>'))
		->and(substr_count($page, '<td>'))->toBe(substr_count($page, '</td>'));
	expect(file_get_contents($this->directory . '/message'))->toContain('To: ops@example.com');
});

test('the test page reports a failed message as text and keeps the recipient hint readable', function () {
	global $config;

	$config[OPTIONS_CLI]['settings_from_email'] = 'bad <address<u>';
	expect(mail_test_page())->toContain('Bad email format')->not->toContain('address<u>');

	$config[OPTIONS_CLI]['settings_from_email'] = 'cacti@example.com';
	$config[OPTIONS_CLI]['settings_test_email'] = null;
	expect(mail_test_page())->toContain('No recipient address set!!<br>If using the <i>Test Mail</i> link, please set the <b>Alert e-mail</b> setting.');
});

test('an SMTP server without a stored user name can be tested', function () {
	global $config;

	$config[OPTIONS_CLI]['settings_how']       = '2';
	$config[OPTIONS_CLI]['settings_ping_mail'] = '0';
	unset($config[OPTIONS_CLI]['settings_smtp_username'], $config[OPTIONS_CLI]['settings_smtp_password']);

	expect(mail_test_page())->toContain('SMTP error', 'Message Not Sent');

	$config[OPTIONS_CLI]['settings_ping_mail'] = '1';
	expect(mail_test_page())->toContain('<b>Authentication</b>: false')->not->toContain('Username');
});

test('the test page names the OAuth 2 method', function () {
	global $config;

	$config[OPTIONS_CLI]['settings_how'] = '3';

	expect(mail_test_page())->toContain('<b>Method</b>: OAuth 2', 'No OAuth2 refresh token is specified')
		->not->toContain('Mailer Class');
});

test('a failed message logs one backtrace line under MAILER', function () {
	touch($this->directory . '/fail');

	expect(mailer('cacti@example.com', 'ops@example.com', subject: 'Report', body: 'Body'))->not->toBe('');

	$log = file_get_contents($this->directory . '/cacti.log');

	expect($log)->toContain('MAILER WARNING: Mail failed', 'MAILER WARNING Backtrace:')
		->not->toMatch('/MAILER 1$/m');
	expect(substr_count($log, 'Backtrace:'))->toBe(1);
});

test('recipients can be given as an address to name list', function () {
	expect(parse_email_details(['Ops@example.com' => 'Operations', 'noc@example.com' => '']))->toBe([
		'ops@example.com' => ['name' => 'Operations', 'email' => 'ops@example.com'],
		'noc@example.com' => ['name' => '', 'email' => 'noc@example.com'],
	]);
	expect(parse_email_details(['a@example.com,b@example.com', ['email' => 'c@example.com', 'name' => 'C']]))->toBe([
		'a@example.com' => ['name' => '', 'email' => 'a@example.com'],
		'b@example.com' => ['name' => '', 'email' => 'b@example.com'],
		'c@example.com' => ['name' => 'C', 'email' => 'c@example.com'],
	]);

	expect(mailer('cacti@example.com', ['ops@example.com' => 'Operations'], subject: 'Report', body: 'Body'))->toBe('');
	expect(file_get_contents($this->directory . '/message'))->toContain('To: Operations <ops@example.com>');
});

test('an attachment without graph details leaves the graph tags of other graphs alone', function () {
	$raised = [];

	set_error_handler(function (int $number, string $text) use (&$raised) : bool {
		$raised[] = $text;

		return true;
	});

	try {
		$error = mailer('cacti@example.com', 'ops@example.com', subject: 'Report', body: 'See <GRAPH:5:7>', attachments: [
			['attachment' => 'text', 'filename' => 'note.txt', 'mime_type' => 'text/plain'],
			['attachment' => 'data', 'filename' => 'graph.png', 'mime_type' => 'image/png', 'local_graph_id' => 5, 'timespan' => 7],
		]);
	} finally {
		restore_error_handler();
	}

	expect($error)->toBe('')->and($raised)->toBe([]);
	expect(quoted_printable_decode(file_get_contents($this->directory . '/message')))->toContain("See <img src='cid:")->not->toContain('<GRAPH:');
});

test('an administrative e-mail carries its subject and message as text', function () {
	expect(admin_email('Notice <i>', 'Device a & <i>b</i>'))->toBeTrue();

	$message = quoted_printable_decode(file_get_contents($this->directory . '/message'));

	expect($message)->toContain('<h2>Notice &lt;i&gt;</h2>', '<p>Device a &amp; &lt;i&gt;b&lt;/i&gt;</p>');

	// A plugin may pass a message it has already escaped
	admin_email('Notice', 'a &amp; b');
	expect(quoted_printable_decode(file_get_contents($this->directory . '/message')))->toContain('<p>a &amp; b</p>');
});

test('the test page shows a server reply that is not UTF-8', function () {
	global $config;

	file_put_contents($this->directory . '/fail', "Bo\xEEte refus\xE9e");
	expect(mail_test_page())->toContain('Bo?te refus?e')->not->toContain('Success!');

	$config[OPTIONS_CLI]['settings_how']       = '2';
	$config[OPTIONS_CLI]['settings_ping_mail'] = '0';
	$config[OPTIONS_CLI]['settings_smtp_host'] = "caf\xE9.invalid";
	expect(mail_test_page())->toContain('SMTP error', 'caf?.invalid', 'Message Not Sent');
});

test('an administrative e-mail keeps a message that is not UTF-8', function () {
	expect(admin_email("Arr\xEAt", "D\xE9faut <i>"))->toBeTrue();

	[$text, $html] = mail_settings_parts($this->directory . '/message');

	expect($html)->toContain('<h2>Arr?t</h2>', '<p>D?faut &lt;i&gt;</p>');
	expect($text)->toContain('Arr?t', 'D?faut <i>');
});

test('the plain-text part of an administrative e-mail is readable', function () {
	admin_email("Poller 'a'", "Device \"b\" isn't <b>up</b> & running\nSee log");

	[$text, $html] = mail_settings_parts($this->directory . '/message');

	expect($html)->toContain('Device &quot;b&quot; isn&apos;t &lt;b&gt;up&lt;/b&gt; &amp; running');
	expect($text)->toContain("\nPoller 'a'\n", "\nDevice \"b\" isn't <b>up</b> & running\nSee log")
		->toContain('The Cacti Server below generated an error that needs to be addressed.')
		->not->toMatch('/&(?:amp|lt|gt|quot|apos|#\d+);/');

	// Text that a plugin has escaped reads the same in both parts
	admin_email('Notice', 'Protocol is &lt;b&gt;x&lt;/b&gt;');

	[$text, $html] = mail_settings_parts($this->directory . '/message');

	expect($html)->toContain('<p>Protocol is &lt;b&gt;x&lt;/b&gt;</p>');
	expect($text)->toContain('Protocol is <b>x</b>');
});

test('recipients without a name or an address are read as empty text', function () {
	$raised = [];

	set_error_handler(function (int $number, string $text) use (&$raised) : bool {
		$raised[] = $text;

		return true;
	});

	try {
		$details = parse_email_details([['email' => 'a@example.com', 'name' => null], ['email' => null, 'name' => 'B']]);
	} finally {
		restore_error_handler();
	}

	expect($details)->toBe([
		'a@example.com' => ['name' => '', 'email' => 'a@example.com'],
		''              => ['name' => 'B', 'email' => ''],
	])->and($raised)->toBe([]);
});
