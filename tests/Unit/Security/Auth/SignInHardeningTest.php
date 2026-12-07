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
 * Local sign-in, account lock and CSRF failure behaviour. The sign-in cases
 * run the unchanged lib/auth.php functions against a disposable MariaDB
 * database (see tests/fixtures/Core/LocalSignInProbe.php).
 */

function sign_in_probe(string $fixture, string $case = '') : array {
	$output = [];
	$status = 0;

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 3) . '/fixtures/Core/' . $fixture) . ($case === '' ? '' : ' ' . escapeshellarg($case)) . ' 2>&1', $output, $status);

	$text = implode("\n", $output);

	expect($status)->toBe(0, $text);

	$result = json_decode($text, true);

	expect($result)->toBeArray($text);

	return $result;
}

$no_database = !getenv('PROCESS_DB_HOST');
$why         = 'Set PROCESS_DB_HOST to a disposable server with CREATE DATABASE permission';

test('every failed local sign-in returns the same message', function () {
	$messages = sign_in_probe('LocalSignInProbe.php', 'messages');

	expect(array_unique(array_values($messages)))->toBe(['Access Denied!  Login Failed.']);
})->skip($no_database, $why);

test('each local sign-in verifies exactly one password hash at the default cost', function () {
	$result = sign_in_probe('LocalSignInProbe.php', 'verifies');
	$prefix = $result['bcrypt_prefix'];

	foreach (['unknown', 'disabled', 'wrong password', 'right password'] as $label) {
		expect($result[$label]['verifies'])->toBe(1, $label)
			->and($result[$label]['prefixes'][0] ?? '')->toBe($prefix, $label);
	}

	expect($result['unknown']['signed_in'])->toBeFalse()
		->and($result['disabled']['signed_in'])->toBeFalse()
		->and($result['wrong password']['signed_in'])->toBeFalse()
		->and($result['right password']['signed_in'])->toBeTrue();
})->skip($no_database, $why);

test('an administrator lock survives a correct password while a failed-attempt lock still expires', function () {
	$result = sign_in_probe('LocalSignInProbe.php', 'lockout');

	expect($result['probe-admin-locked'])->toMatchArray(['signed_in' => false, 'locked' => 'on'])
		->and($result['probe-recent-lock'])->toMatchArray(['signed_in' => false, 'locked' => 'on'])
		->and($result['probe-expired-lock'])->toMatchArray(['signed_in' => true, 'locked' => '']);
})->skip($no_database, $why);

test('only a rejected user password counts toward an LDAP or domain account lockout', function () {
	expect(sign_in_probe('LocalSignInProbe.php', 'ldap'))->toBe([
		'ldap: unreachable directory'     => '0:open',
		'domain: unreachable directory'   => '0:open',
		'ldap: directory timeout'         => '0:open',
		'domain: directory timeout'       => '0:open',
		'ldap: search account rejected'   => '0:open:configuration error',
		'domain: search account rejected' => '0:open:configuration error',
		'ldap: search account missing'    => '0:open:configuration error',
		'domain: search account missing'  => '0:open:configuration error',
		'ldap: user not in directory'     => '0:open',
		'domain: user not in directory'   => '0:open',
		'domain: no domain configuration' => '0:open',
		'ldap: password rejected'         => '3:locked',
		'domain: password rejected'       => '3:locked',
	]);
})->skip($no_database, $why);

test('an install without a stored form token secret creates and keeps its own random secret', function () {
	expect(sign_in_probe('LocalSignInProbe.php', 'csrf_secret'))->toBe([
		'random secret'     => true,
		'stored'            => true,
		'same next request' => true,
		'invalid replaced'  => true,
		'install pending'   => true,
		'shipped file'      => true,
		'packaged file'     => true,
		'missing file'      => true,
		'stored kept'       => true,
	]);
})->skip($no_database, $why);

test('a legacy No Authentication setting moves to local sign-in without signing anyone in', function () {
	$result = sign_in_probe('LocalSignInProbe.php', 'noauth');

	expect($result)->toBe([
		'session_user'  => null,
		'password_kept' => true,
		'auth_method'   => '1',
		'redirected'    => false,
	]);
})->skip($no_database, $why);

test('a CSRF failure replaces the session id and discards the old session', function () {
	expect(sign_in_probe('CsrfFailureSessionProbe.php'))->toBe([
		'id_changed'    => true,
		'old_id_stored' => false,
	]);
});

// The probe stubs api_user_realm_auth() to allow every page, so the Location
// it reports is the referer the function chose, not a realm fallback.
test('the post-sign-in redirect stays on this site for a web-root install', function (string $key, string $value, string $theme, string $location) {
	$probe = dirname(__DIR__, 3) . '/fixtures/Core/AuthLoginRedirectProbe.php';
	$out   = [];

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg($key) . ' ' . escapeshellarg($value) . ' ' . escapeshellarg($theme) . ' 2>&1', $out);

	expect(json_decode(implode("\n", $out), true))->toBe(['Location: ' . $location], implode("\n", $out));
})->with([
	'request uri'              => ['REQUEST_URI', '/graph_view.php?action=tree', '', '/graph_view.php?action=tree'],
	'referer on this site'     => ['HTTP_REFERER', 'http://cacti.test/host.php?id=4', '', '/host.php?id=4'],
	'sign-in form request'     => ['REQUEST_URI', '/index.php?action=login', '', '/index.php'],
	'sign-in form referer'     => ['HTTP_REFERER', 'http://cacti.test/index.php?action=login', '', '/index.php'],
	'request uri, rejected'    => ['REQUEST_URI', '/.?action=login./graph_view.php', '', 'index.php'],
	'referer, rejected'        => ['HTTP_REFERER', 'http://cacti.test/.?action=login./graph_view.php', '', 'index.php'],
	'redirect url, rejected'   => ['REDIRECT_URL', '/.?action=login./graph_view.php', '', 'index.php'],
]);

test('the change password page returns an account it cannot change to the saved return page', function () {
	expect(sign_in_probe('ChangePasswordReturnProbe.php', 'http://cacti.test/cacti/auth_changepassword.php'))
		->toBe(['Location: /cacti/index.php']);

	$probe = dirname(__DIR__, 3) . '/fixtures/Core/ChangePasswordReturnProbe.php';
	$out   = [];

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' ' . escapeshellarg('http://cacti.test/cacti/auth_changepassword.php') . ' ' . escapeshellarg('/cacti/plugins/thold/thold.php') . ' 2>&1', $out);

	expect(json_decode(implode("\n", $out), true))->toBe(['Location: /cacti/plugins/thold/thold.php'], implode("\n", $out));
});
