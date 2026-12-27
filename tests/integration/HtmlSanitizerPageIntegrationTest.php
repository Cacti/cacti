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
 * Administrator-supplied HTML that Cacti renders on purpose, read from a real
 * MariaDB settings table and served by the real Apache/PHP page code:
 *
 * - the Basic Auth login failure message (basic_auth_fail_message), shown by
 *   auth_display_custom_error_message() when the web server passes no user;
 * - the password reset e-mail body (secnotify_chpass_message), sent by
 *   auth_resetpassword.php through a sendmail transport that writes the message
 *   to a spool directory shared with this test.
 *
 * tests/e2e/html_sanitizer_docker.sh starts the disposable stack and runs this
 * file with CACTI_TEST_BASE_URL, CACTI_TEST_DB_* and CACTI_TEST_MAIL_SPOOL set.
 * Without CACTI_TEST_BASE_URL the tests are skipped.
 */

function html_sanitizer_it_pdo() : PDO {
	$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
		getenv('CACTI_TEST_DB_HOST') ?: 'mariadb',
		(int) (getenv('CACTI_TEST_DB_PORT') ?: 3306),
		getenv('CACTI_TEST_DB_NAME') ?: 'cacti');

	return new PDO($dsn, (string) getenv('CACTI_TEST_DB_USER'), (string) getenv('CACTI_TEST_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function html_sanitizer_it_setting(PDO $pdo, string $name, string $value) : void {
	$pdo->prepare('REPLACE INTO settings (name, value) VALUES (?, ?)')->execute([$name, $value]);
}

/**
 * @return array{0: int, 1: string}
 */
function html_sanitizer_it_request(string $path, ?array $post = null, string $jar = '') : array {
	$curl = curl_init(rtrim((string) getenv('CACTI_TEST_BASE_URL'), '/') . '/' . $path);

	curl_setopt_array($curl, [
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_FOLLOWLOCATION => false,
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_COOKIEJAR      => $jar,
		CURLOPT_COOKIEFILE     => $jar,
	]);

	if ($post !== null) {
		curl_setopt($curl, CURLOPT_POST, true);
		curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($post));
	}

	$body   = (string) curl_exec($curl);
	$status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

	return [$status, $body];
}

function html_sanitizer_it_dom(string $html) : DOMXPath {
	$document = new DOMDocument();
	$previous = libxml_use_internal_errors(true);

	try {
		$document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
	} finally {
		libxml_clear_errors();
		libxml_use_internal_errors($previous);
	}

	return new DOMXPath($document);
}

/**
 * The HTML part of the newest message in the spool, decoded.
 */
function html_sanitizer_it_mail_html(string $spool) : string {
	$files = glob($spool . '/*.eml') ?: [];

	expect($files)->not->toBeEmpty();
	usort($files, static fn (string $a, string $b) : int => filemtime($a) <=> filemtime($b) ?: strcmp($a, $b));

	$message = (string) file_get_contents((string) end($files));

	if (preg_match('/Content-Type: text\/html; charset=utf-8\r?\nContent-Transfer-Encoding: (quoted-printable|base64)\r?\n\r?\n(.*?)\r?\n--/s', $message, $part) !== 1) {
		throw new RuntimeException('The captured message has no HTML part');
	}

	return $part[1] === 'base64' ? (string) base64_decode($part[2], true) : quoted_printable_decode($part[2]);
}

beforeEach(function () {
	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (getenv('CACTI_TEST_BASE_URL') === false || !extension_loaded('pdo_mysql') || !extension_loaded('curl')) {
		return;
	}

	$this->pdo = html_sanitizer_it_pdo();
	$this->jar = tempnam(sys_get_temp_dir(), 'sanitizer-jar-');
	$saved     = $this->pdo->query("SELECT name, value FROM settings WHERE name IN ('auth_method', 'basic_auth_fail_message', 'secnotify_chpass_message', 'settings_how', 'settings_sendmail_path', 'settings_from_email', 'base_url')");

	$this->saved = $saved->fetchAll(PDO::FETCH_KEY_PAIR);
})->skip(fn () => getenv('CACTI_TEST_BASE_URL') === false || !extension_loaded('pdo_mysql') || !extension_loaded('curl'), 'Run tests/e2e/html_sanitizer_docker.sh to start the disposable Cacti stack for this test.');

afterEach(function () {
	if (!isset($this->pdo)) {
		return;
	}

	foreach (['auth_method', 'basic_auth_fail_message', 'secnotify_chpass_message', 'settings_how', 'settings_sendmail_path', 'settings_from_email', 'base_url'] as $name) {
		if (array_key_exists($name, $this->saved)) {
			html_sanitizer_it_setting($this->pdo, $name, (string) $this->saved[$name]);
		} else {
			$this->pdo->prepare('DELETE FROM settings WHERE name = ?')->execute([$name]);
		}
	}

	$this->pdo->exec("DELETE FROM user_auth WHERE username = 'sanitizerreset'");

	if (is_file($this->jar)) {
		unlink($this->jar);
	}
});

test('the Basic Auth failure page renders the stored message with its formatting and without active content', function () {
	html_sanitizer_it_setting($this->pdo, 'auth_method', '2');
	html_sanitizer_it_setting($this->pdo, 'basic_auth_fail_message',
		'<p>Ask the <strong>service desk</strong> at <a href="https://help.example.org/access" onclick="track()">the help page</a>'
		. ' or <a href="javascript:void(0)">here</a>.</p><script>window.hacked = 1</script>'
		. '<img src="https://cdn.example.org/logo.png" alt="Logo" onerror="window.hacked = 1"><iframe src="https://example.org/"></iframe>');

	[$status, $body] = html_sanitizer_it_request('index.php', jar: $this->jar);

	expect($body)->toContain('Web Basic Authentication configured');

	$xpath = html_sanitizer_it_dom($body);
	$box   = $xpath->query('//div[contains(@class, "ui-state-error")]')->item(0);

	expect($box)->not->toBeNull()
		->and($xpath->query('.//strong[. = "service desk"]', $box)->length)->toBe(1)
		->and($xpath->query('.//a[@href = "https://help.example.org/access"]', $box)->length)->toBe(1)
		->and($xpath->query('.//a[@href = "https://help.example.org/access"]/@rel', $box)->item(0)?->nodeValue)->toBe('noopener noreferrer')
		->and($xpath->query('.//a[. = "here"]/@href', $box)->length)->toBe(0)
		->and($xpath->query('.//img[@src = "https://cdn.example.org/logo.png" and @alt = "Logo"]', $box)->length)->toBe(1)
		->and($xpath->query('.//script | .//iframe | .//@*[starts-with(name(), "on")]', $box)->length)->toBe(0)
		->and($body)->not->toContain('window.hacked');
});

test('the Basic Auth failure page shows a plain-text message as the same text', function () {
	html_sanitizer_it_setting($this->pdo, 'auth_method', '2');
	html_sanitizer_it_setting($this->pdo, 'basic_auth_fail_message', 'Contact IT & Security if 2 < 3');

	[, $body] = html_sanitizer_it_request('index.php', jar: $this->jar);

	$xpath = html_sanitizer_it_dom($body);

	expect($xpath->query('//div[contains(@class, "ui-state-error")]/p[2]')->item(0)?->textContent)->toBe('Contact IT & Security if 2 < 3');
});

test('the password reset e-mail keeps the template formatting and the reset link and removes active content', function () {
	$spool = (string) getenv('CACTI_TEST_MAIL_SPOOL');

	expect($spool)->toBeDirectory();

	foreach (glob($spool . '/*.eml') ?: [] as $old) {
		unlink($old);
	}

	html_sanitizer_it_setting($this->pdo, 'auth_method', '1');
	html_sanitizer_it_setting($this->pdo, 'settings_how', '1');
	html_sanitizer_it_setting($this->pdo, 'settings_sendmail_path', '/usr/local/bin/sanitizer-capture-sendmail');
	html_sanitizer_it_setting($this->pdo, 'settings_from_email', 'cacti@example.org');
	html_sanitizer_it_setting($this->pdo, 'base_url', 'https://cacti.example.org');
	html_sanitizer_it_setting($this->pdo, 'secnotify_chpass_message',
		'<p>Hello <b><USERNAME></b>,</p><p><a href="<PWDRESETLINK>" onmouseover="steal()">Reset your password</a></p>'
		. '<form action="https://evil.example.org/"><input name="password"></form><style>p { display: none }</style>');

	$this->pdo->prepare("INSERT INTO user_auth (username, password, realm, full_name, email_address, enabled, password_change)
		VALUES ('sanitizerreset', '!', 0, 'Reset Fixture', 'reset@example.org', 'on', 'on')")->execute();

	[, $form] = html_sanitizer_it_request('auth_resetpassword.php', jar: $this->jar);

	expect(preg_match('/name=["\']__csrf_magic["\'][^>]*value=["\']([^"\']+)["\']/', $form, $token))->toBe(1);

	[$status] = html_sanitizer_it_request('auth_resetpassword.php', [
		'__csrf_magic' => html_entity_decode($token[1], ENT_QUOTES | ENT_HTML5),
		'action'       => 'resetrequest',
		'identity'     => 'sanitizerreset',
	], $this->jar);

	expect($status)->toBe(200);

	$html  = html_sanitizer_it_mail_html($spool);
	$xpath = html_sanitizer_it_dom($html);
	$link  = $xpath->query('//a')->item(0);

	expect($xpath->query('//b[. = "sanitizerreset"]')->length)->toBe(1)
		->and($link)->not->toBeNull()
		->and($link->getAttribute('href'))->toMatch('~^https://cacti\.example\.org/auth_resetpassword\.php\?action=formreset&hash=[A-Za-z0-9]+$~')
		->and($link->getAttribute('rel'))->toBe('noopener noreferrer')
		->and($link->hasAttribute('onmouseover'))->toBeFalse()
		->and($xpath->query('//form | //input | //style')->length)->toBe(0)
		->and($html)->not->toContain('evil.example.org');
});
