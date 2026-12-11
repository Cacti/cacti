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

$root = dirname(__DIR__, 4);

if (!function_exists(__NAMESPACE__ . '\\read_config_option') && !function_exists('\\read_config_option')) {
	function read_config_option($name) {
		return '';
	}
}

if (!function_exists(__NAMESPACE__ . '\\cacti_sizeof') && !function_exists('\\cacti_sizeof')) {
	function cacti_sizeof($array): int {
		return is_array($array) || $array instanceof Countable ? count($array) : 0;
	}
}

require_once $root . '/lib/auth.php';

/* is_trusted_proxy() and the forwarded-header gate in get_basic_auth_username()
 * ensure client-supplied HTTP_ identity headers are only honored when the request
 * arrives from a proxy that config.php lists in $trusted_proxies. The web-server-set
 * REMOTE_USER path is not proxy-gated. */

function reset_identity_env(array $server, array $trusted): void {
	foreach (['PHP_AUTH_USER', 'REMOTE_USER', 'REDIRECT_REMOTE_USER',
		'HTTP_X_FORWARDED_USER', 'HTTP_PHP_AUTH_USER', 'HTTP_REMOTE_USER',
		'HTTP_REDIRECT_REMOTE_USER', 'REMOTE_ADDR'] as $key) {
		unset($_SERVER[$key]);
	}

	foreach ($server as $key => $value) {
		$_SERVER[$key] = $value;
	}

	$GLOBALS['config']['trusted_proxies']                = $trusted;
	$GLOBALS['config']['auth_basic_allow_php_auth_user'] = false;
}

test('is_trusted_proxy is false when the trusted list is empty', function () {
	reset_identity_env(['REMOTE_ADDR' => '10.0.0.1'], []);
	expect(is_trusted_proxy())->toBeFalse();
});

test('is_trusted_proxy is false when REMOTE_ADDR is not in the trusted list', function () {
	reset_identity_env(['REMOTE_ADDR' => '203.0.113.9'], ['10.0.0.1']);
	expect(is_trusted_proxy())->toBeFalse();
});

test('is_trusted_proxy is true on an exact REMOTE_ADDR match', function () {
	reset_identity_env(['REMOTE_ADDR' => '10.0.0.1'], ['10.0.0.2', '10.0.0.1']);
	expect(is_trusted_proxy())->toBeTrue();
});

test('is_trusted_proxy is false when REMOTE_ADDR is unset', function () {
	reset_identity_env([], ['10.0.0.1']);
	expect(is_trusted_proxy())->toBeFalse();
});

test('is_trusted_proxy matches an IPv6 proxy across text representations', function () {
	reset_identity_env(['REMOTE_ADDR' => '0:0:0:0:0:0:0:1'], ['::1']);
	expect(is_trusted_proxy())->toBeTrue();
});

test('is_trusted_proxy matches when REMOTE_ADDR is the compact IPv6 form', function () {
	reset_identity_env(['REMOTE_ADDR' => '::1'], ['0:0:0:0:0:0:0:1']);
	expect(is_trusted_proxy())->toBeTrue();
});

test('is_trusted_proxy rejects a different IPv6 address', function () {
	reset_identity_env(['REMOTE_ADDR' => '::2'], ['::1']);
	expect(is_trusted_proxy())->toBeFalse();
});

test('is_trusted_proxy does not equate IPv4-mapped and bare IPv4 forms', function () {
	reset_identity_env(['REMOTE_ADDR' => '::ffff:10.0.0.1'], ['10.0.0.1']);
	expect(is_trusted_proxy())->toBeFalse();
});

test('is_trusted_proxy still matches a malformed non-IP entry by exact string', function () {
	reset_identity_env(['REMOTE_ADDR' => 'not-an-ip'], ['not-an-ip']);
	expect(is_trusted_proxy())->toBeTrue();
});

test('forwarded X-Forwarded-User is ignored from an untrusted client', function () {
	reset_identity_env([
		'REMOTE_ADDR'           => '203.0.113.9',
		'HTTP_X_FORWARDED_USER' => 'admin',
	], []);
	expect(get_basic_auth_username())->toBeFalse();
});

test('forwarded HTTP_REMOTE_USER is ignored from an untrusted client', function () {
	reset_identity_env([
		'REMOTE_ADDR'      => '203.0.113.9',
		'HTTP_REMOTE_USER' => 'admin',
	], ['10.0.0.1']);
	expect(get_basic_auth_username())->toBeFalse();
});

test('forwarded X-Forwarded-User is honored from a trusted proxy', function () {
	reset_identity_env([
		'REMOTE_ADDR'           => '10.0.0.1',
		'HTTP_X_FORWARDED_USER' => 'admin',
	], ['10.0.0.1']);
	expect(get_basic_auth_username())->toBe('admin');
});

test('forwarded HTTP_REMOTE_USER is honored from a trusted proxy', function () {
	reset_identity_env([
		'REMOTE_ADDR'      => '10.0.0.1',
		'HTTP_REMOTE_USER' => 'proxyuser',
	], ['10.0.0.1']);
	expect(get_basic_auth_username())->toBe('proxyuser');
});

test('web-server-set REMOTE_USER is honored regardless of proxy trust', function () {
	reset_identity_env([
		'REMOTE_ADDR' => '203.0.113.9',
		'REMOTE_USER' => 'svcaccount',
	], []);
	expect(get_basic_auth_username())->toBe('svcaccount');
});

test('an untrusted client cannot override the web-server REMOTE_USER via a forwarded header', function () {
	reset_identity_env([
		'REMOTE_ADDR'           => '203.0.113.9',
		'REMOTE_USER'           => 'svcaccount',
		'HTTP_X_FORWARDED_USER' => 'attacker',
	], []);
	expect(get_basic_auth_username())->toBe('svcaccount');
});

test('PHP_AUTH_USER is rejected until upstream password verification is explicitly configured', function () {
	reset_identity_env(['REMOTE_ADDR' => '203.0.113.9', 'PHP_AUTH_USER' => 'admin'], []);
	expect(get_basic_auth_username())->toBeFalse();
	$GLOBALS['config']['auth_basic_allow_php_auth_user'] = true;
	expect(get_basic_auth_username())->toBe('admin');
});

test('a decoded Basic header cannot replace a verified server identity', function () {
	reset_identity_env(['REMOTE_USER' => 'verified', 'PHP_AUTH_USER' => 'unverified'], []);
	$GLOBALS['config']['auth_basic_allow_php_auth_user'] = true;
	expect(get_basic_auth_username())->toBe('verified');
});

test('malformed server identity arrays are rejected', function () {
	reset_identity_env(['REMOTE_USER' => ['admin']], []);
	expect(get_basic_auth_username())->toBeFalse();
});
