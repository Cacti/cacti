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
 * Feature: Sign-in Throttling
 *
 * Each scenario sends requests through the unchanged sign-in page, one PHP
 * process per request, with the counts kept in the rate_limiter_state table
 * of the MariaDB test database and the default settings (10 attempts per
 * account and address, 200 per address, over 10 minutes).
 */

use Cacti\Tests\Helpers\RateLimiter\TestDatabase;

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__, 2) . '/Helpers/RateLimiter/TestDatabase.php';

beforeEach(function () {
	// ->skip() on this hook is checked only after the hook runs, so leave before the setup it guards
	if (!TestDatabase::configured()) {
		return;
	}

	TestDatabase::createTable(TestDatabase::connect());
})->skip(fn () => !TestDatabase::configured(), 'Set CACTI_RATELIMIT_DB_HOST to run the rate limiter scenarios.');

function throttled_sign_in(string $address, string $password, string $name = 'alice', string $database = '') : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/Fixtures/LoginThrottleProbe.php', ['login-success', $address, $password, 'database', $name, $database]);
}

it('throttles repeated failed sign-ins from one address while another address still signs in', function () {
	// Given someone at 192.0.2.10 has entered a wrong password for alice ten times
	for ($attempt = 1; $attempt <= 10; $attempt++) {
		expect(throttled_sign_in('192.0.2.10', 'wrong')['redirected'])->toBeFalse();
	}

	// When they then try the right password from the same address
	$throttled = throttled_sign_in('192.0.2.10', 'secret');

	// And alice signs in from her own address
	$elsewhere = throttled_sign_in('198.51.100.7', 'secret');

	// Then the first attempt is refused with the usual failure message and no password check
	expect($throttled['redirected'])->toBeFalse()
		->and($throttled['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($throttled['credential_checks'])->toBe(0)
		->and($throttled['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.10" reason="rate_limited"');

	// And alice is signed in
	expect($elsewhere['redirected'])->toBeTrue()
		->and($elsewhere['session_user'])->toBe(7);
});

it('lets a user who mistyped a few times sign in and start again from zero', function () {
	// Given alice mistyped her password three times
	for ($attempt = 1; $attempt <= 3; $attempt++) {
		throttled_sign_in('203.0.113.20', 'wrong');
	}

	// When she then signs in with the right password
	$signed = throttled_sign_in('203.0.113.20', 'secret');

	// Then she is signed in and her address has no account count left
	expect($signed['redirected'])->toBeTrue()
		->and($signed['account_counted'])->toBeFalse();
});

it('counts every address of one IPv6 /64 network together', function () {
	// Given ten wrong passwords for alice from different addresses in 2001:db8:5:6::/64
	for ($host = 1; $host <= 10; $host++) {
		throttled_sign_in('2001:db8:5:6::' . dechex($host), 'wrong');
	}

	// When another address of that network tries the right password
	$throttled = throttled_sign_in('2001:db8:5:6::ff', 'secret');

	// Then it is refused without a password check
	expect($throttled['redirected'])->toBeFalse()
		->and($throttled['credential_checks'])->toBe(0);
});

it('signs a user in on a database the upgrade has not reached yet and logs the problem once', function () {
	// Given the database has no rate_limiter_state table, as before the 1.3.0 upgrade
	TestDatabase::connect()->exec('DROP TABLE rate_limiter_state');

	// When alice signs in with the right password
	$signed = throttled_sign_in('192.0.2.40', 'secret');

	// Then she is signed in, and the request logged one error about throttling
	$errors = array_filter($signed['log'], static fn (string $line) : bool => str_starts_with($line, 'ERROR: Sign-in throttling is unavailable'));

	expect($signed['redirected'])->toBeTrue()
		->and($signed['session_user'])->toBe(7)
		->and($errors)->toHaveCount(1);
});

it('refuses sign-in attempts that arrive while the throttle record is busy, rather than letting them through', function () {
	// Given another request holds the throttle record of the address 192.0.2.50
	$holder = TestDatabase::connect();
	$holder->beginTransaction();
	(new \Cacti\RateLimiter\DatabaseStorage($holder, TestDatabase::SECRET))->withLock('auth_login_address:192.0.2.50', static fn () : null => null);

	try {
		// When alice tries the right password from that address
		$attempt = throttled_sign_in('192.0.2.50', 'secret');
	} finally {
		$holder->rollBack();
	}

	// Then the attempt is refused like a throttled one, without a password check
	expect($attempt['redirected'])->toBeFalse()
		->and($attempt['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($attempt['credential_checks'])->toBe(0)
		->and($attempt['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.50" reason="rate_limited"');

	// And once the record is free she signs in
	expect(throttled_sign_in('192.0.2.50', 'secret')['redirected'])->toBeTrue();
});

it('keeps throttling a password guessed under many spellings that reach one account', function () {
	// Given ten wrong passwords from 192.0.2.60, each under a different spelling that resolves to alice
	for ($spelling = 1; $spelling <= 10; $spelling++) {
		expect(throttled_sign_in('192.0.2.60', 'wrong', 'alice-' . $spelling)['redirected'])->toBeFalse();
	}

	// When the right password arrives under yet another spelling
	$attempt = throttled_sign_in('192.0.2.60', 'secret', 'alice-11');

	// Then it is refused exactly as a wrong password would be, and the password is never checked
	expect($attempt['redirected'])->toBeFalse()
		->and($attempt['credential_checks'])->toBe(0)
		->and($attempt['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($attempt['log'])->toContain('AUTH FAILURE user="alice-11" realm="local" ip="192.0.2.60" reason="bad_password"');
});

it('refuses an account name with surrounding whitespace without checking the password', function () {
	// When alice signs in with a space before her name
	$attempt = throttled_sign_in('192.0.2.70', 'secret', ' alice');

	// Then she gets the usual failure and no password check happens
	expect($attempt['redirected'])->toBeFalse()
		->and($attempt['credential_checks'])->toBe(0)
		->and($attempt['error_msg'])->toBe('Access Denied!  Login Failed.');
});

it('lets a user sign in while the database refuses writes, logging the problem once, rather than refusing everyone', function () {
	// Given the database is read-only, as during a failover
	// When alice signs in with the right password
	$signed = throttled_sign_in('192.0.2.80', 'secret', 'alice', 'readonly');

	// Then she is signed in, and the request logged one error about throttling
	$errors = array_filter($signed['log'], static fn (string $line) : bool => str_starts_with($line, 'ERROR: Sign-in throttling is unavailable'));

	expect($signed['redirected'])->toBeTrue()
		->and($errors)->toHaveCount(1)
		->and(implode("\n", $signed['log']))->not->toContain('rate_limited');
});
