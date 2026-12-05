<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace CactiAccountEmailTemplatesFixture;

use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/vendor/autoload.php';

/*
 * Coverage probe for the account e-mail bodies built from the administrator's
 * templates (secnotify_newuser_message, secnotify_chpass_message):
 *
 * - the new account and changed password mails of user_admin.php;
 * - the reset request mail of auth_resetpassword.php.
 *
 * Each block is the checked-in code with its original line numbers; the
 * settings and send_mail() are stubs that record the body.
 *
 *   php AccountEmailTemplates.php
 */

const TEMPLATE = '<p>Hello <b><USERNAME></b> on <CACTIURL></p><a href="<PWDRESETLINK>" onclick="x()">reset</a><script>x()</script>';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function read_config_option(string $name) : string {
	return $GLOBALS['settings'][$name] ?? '';
}

function send_mail(mixed $to, mixed $from = null, string $subject = '', string $body = '', mixed $attachments = [], mixed $headers = [], bool $html = false) : string {
	$GLOBALS['sent'][] = [$to, $body, $html];

	return '';
}

function log_user_action(string $username, string $action) : void {
}

function cacti_log(string $message, bool $output = false, string $environ = 'CMDPHP') : void {
}

function get_client_addr() : string {
	return '192.0.2.1';
}

$GLOBALS['settings'] = [
	'secnotify_newuser'         => 'on',
	'secnotify_chpass'          => 'on',
	'secnotify_newuser_message' => TEMPLATE,
	'secnotify_chpass_message'  => TEMPLATE,
];

$locals = [
	'search'             => ['<CACTIURL>', '<USERNAME>', '<PWDRESETLINK>'],
	'replacement'        => ['https://cacti.example.org/', 'jo<b>e', 'https://cacti.example.org/auth_resetpassword.php?action=formreset&hash=ab12'],
	'reset_link_created' => true,
	'original_user'      => [],
	'saved_user'         => [],
	'old_password'       => '',
];
$expected = '<p>Hello <b>jo&lt;b&gt;e</b> on https://cacti.example.org/</p>'
	. '<a href="https://cacti.example.org/auth_resetpassword.php?action=formreset&amp;hash=ab12" rel="noopener noreferrer">reset</a>';

// user_admin.php: a new account, then a changed password
cacti_fixture_source_block($root . '/user_admin.php', __NAMESPACE__, '/^(\t\t\t\tif \(\$save\[\'id\'\] == 0\) \{\n.*?^\t\t\t\t\}\n\n\t\t\t\tif \(\$save\[\'id\'\] > 0\) \{\n.*?^\t\t\t\t\})/ms',
	$locals + ['save' => ['id' => 0, 'email_address' => 'new@example.org']]);
cacti_fixture_source_block($root . '/user_admin.php', __NAMESPACE__, '/^(\t\t\t\tif \(\$save\[\'id\'\] == 0\) \{\n.*?^\t\t\t\t\}\n\n\t\t\t\tif \(\$save\[\'id\'\] > 0\) \{\n.*?^\t\t\t\t\})/ms',
	$locals + ['save' => ['id' => 7, 'email_address' => 'old@example.org']]);

// auth_resetpassword.php: a reset request
cacti_fixture_source_block($root . '/auth_resetpassword.php', __NAMESPACE__, '/^(\t\t\t\t\$body = .*?\n\n\t\t\t\tsend_mail\(.*?\);)/ms',
	$locals + ['user' => ['email_address' => 'reset@example.org', 'username' => 'joe']]);

$sent = $GLOBALS['sent'] ?? [];

check(count($sent) === 3, 'Expected three account mails, got ' . count($sent));

foreach ($sent as [$to, $body, $html]) {
	check($html === true, "The mail to $to was not sent as HTML");
	check($body === $expected, "The mail to $to did not carry the sanitised template: $body");
}

print "PASS: account mails carry the sanitised template with the placeholders as text\n";
