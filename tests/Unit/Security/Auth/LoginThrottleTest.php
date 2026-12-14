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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function login_throttle_probe(string $mode) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/LoginThrottleProbe.php', [$mode]);
}

test('a throttled password sign-in gets the generic failure without a credential check', function () {
	$r = login_throttle_probe('login-throttled');

	expect($r['error'])->toBeTrue()
		->and($r['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($r['credential_checks'])->toBe(0)
		->and($r['session_user'])->toBeNull()
		->and($r['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.10" reason="rate_limited"')
		->and(implode("\n", $r['log']))->toContain("Too many login attempts from IP address '192.0.2.10' for user 'alice'");
});

test('a successful password sign-in is counted and then clears the account count', function () {
	$r = login_throttle_probe('login-success');

	expect($r['redirected'])->toBeTrue()
		->and($r['credential_checks'])->toBe(1)
		->and($r['session_user'])->toBe(7)
		->and($r['account_counted'])->toBeFalse();
});

test('web server basic authentication is not throttled by Cacti', function () {
	$r = login_throttle_probe('login-basic');

	expect($r['redirected'])->toBeTrue()
		->and($r['account_counted'])->toBeFalse()
		->and(implode("\n", $r['log']))->not->toContain('rate_limited');
});

test('a throttled password reset request gets the usual reply without an account lookup', function () {
	$r = login_throttle_probe('reset-throttled');

	expect($r['message'])->toContain('Reset password token was sent. Check your mailbox')
		->and($r['lookups'])->toBe(0)
		->and($r['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.10" reason="rate_limited"')
		->and(implode("\n", $r['log']))->not->toContain('unknown user');
});

test('an allowed password reset request is counted and looked up as before', function () {
	$r = login_throttle_probe('reset-allowed');

	expect($r['message'])->toContain('Reset password token was sent. Check your mailbox')
		->and($r['lookups'])->toBe(1)
		->and($r['account_counted'])->toBeTrue()
		->and(implode("\n", $r['log']))->toContain('Reset password request for unknown user');
});

test('a wrong password resolved to an account is counted against that account', function () {
	$r = login_throttle_probe('login-wrong');

	expect($r['redirected'])->toBeFalse()
		->and($r['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.10" reason="bad_password"');
});

test('a padded account name is refused with the generic failure and no password check', function () {
	$r = login_throttle_probe('login-malformed');

	expect($r['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($r['credential_checks'])->toBe(0)
		->and($r['log'])->toContain('AUTH FAILURE user=" alice" realm="local" ip="192.0.2.10" reason="no_such_user"');
});

test('on a full account count a correct and a wrong password are refused identically, before any provider', function () {
	$right = login_throttle_probe('login-held-right');
	$wrong = login_throttle_probe('login-held-wrong');

	expect($right)->toBe($wrong)
		->and($right['redirected'])->toBeFalse()
		->and($right['session_user'])->toBeNull()
		->and($right['credential_checks'])->toBe(0)
		->and($right['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($right['hash_checks'])->toHaveCount(1)
		->and($right['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.10" reason="bad_password"')
		->and(implode("\n", $right['log']))->toContain("LOGIN FAILED: Local login failed for user 'alice' from IP address '192.0.2.10'.")
		->and(login_throttle_probe('login-resolved'))->toBe($right);
});

test('a wrong password for an existing Login Provider user fills that user\'s account count', function () {
	$r = login_throttle_probe('login-provider-wrong');

	expect($r['credential_checks'])->toBe(1)
		->and($r['resolved_counted'])->toBe([0 => 1])
		->and($r['log'])->toContain('AUTH FAILURE user="alice" realm="domain" ip="192.0.2.10" reason="bad_password"');
});

test('the legacy Local dropdown value counts as the local realm', function () {
	$r = login_throttle_probe('login-dropdown-local');

	expect($r['resolved_counted'])->toBe([0 => 1])
		->and($r['log'])->toContain('AUTH FAILURE user="alice" realm="local" ip="192.0.2.10" reason="bad_password"');
});

test('a realm the configured method does not offer is refused with the generic failure and no credential check', function () {
	$r = login_throttle_probe('login-dropdown-unknown');

	expect($r['error_msg'])->toBe('Access Denied!  Login Failed.')
		->and($r['credential_checks'])->toBe(0)
		->and($r['redirected'])->toBeFalse()
		->and($r['log'])->toContain('AUTH FAILURE user="alice" realm="ldap" ip="192.0.2.10" reason="no_such_user"');
});

test('a correct password signs in and clears the account count, as it clears the per-name count', function () {
	$r = login_throttle_probe('login-success-after-failures');

	expect($r['redirected'])->toBeTrue()
		->and($r['credential_checks'])->toBe(1)
		->and($r['resolved_counted'])->toBeNull()
		->and($r['account_counted'])->toBeFalse();
});

test('a first-time directory user created from the template account clears the per-name count and the new account\'s count', function () {
	$r = login_throttle_probe('login-provider-template');

	expect($r['redirected'])->toBeTrue()
		->and($r['template_created'])->toBe(['alice', 1001])
		->and($r['session_user'])->toBe(8)
		->and($r['directory_name_counted'])->toBeFalse()
		->and($r['signed_in_counted'])->toBeNull();
});

test('a provider that signs a name in as another account clears that account\'s count and leaves the typed name\'s account count alone', function () {
	$r = login_throttle_probe('login-provider-alias');

	expect($r['redirected'])->toBeTrue()
		->and($r['session_user'])->toBe(8)
		->and($r['signed_in_counted'])->toBeNull()
		->and($r['resolved_counted'])->toBe([0 => 4]);
});

test('a withheld attempt checks what a wrong password would: an enabled account\'s stored hash, else the decoy at the cost used for new local passwords, through the login verifier and only for a non-empty password', function () {
	$provider = login_throttle_probe('login-held-provider-wrong');

	expect(login_throttle_probe('login-held-wrong')['hash_checks'])->toBe(['$2y$11$abcdefghijklmnopqrstuu5Sc0tNl0VnNnGh8i7ALf0tKa5U/2KKe'])
		->and(login_throttle_probe('login-held-wrong')['stored_hash_query'])->toContain("enabled = 'on'")
		->and($provider['credential_checks'])->toBe(0)
		->and($provider['hash_checks'])->toHaveCount(1)
		->and(password_get_info($provider['hash_checks'][0])['options']['cost'])->toBe(cacti_password_algorithm()[1]['cost'])
		->and(login_throttle_probe('login-held-empty')['hash_checks'])->toBe([])
		->and(login_throttle_probe('login-held-empty')['credential_checks'])->toBe(0);
});
