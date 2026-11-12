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
 * Two brute-force defenses: the failed-attempt counter must increment atomically
 * in the database (a read-modify-write in PHP lets concurrent guesses undercount
 * past the lockout threshold), and an unknown username must cost the same as a
 * known one (otherwise the hash-vs-immediate-return timing delta enumerates
 * valid usernames).
 */

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';

$authSrc = file_get_contents(dirname(__DIR__, 2) . '/lib/auth.php');

function _auth_fn_body(string $src, string $fn): string {
	$start = strpos($src, "function $fn(");
	expect($start)->not->toBeFalse();

	$depth = 0;
	$len   = strlen($src);

	for ($i = strpos($src, '{', $start); $i < $len; $i++) {
		if ($src[$i] === '{') {
			$depth++;
		} elseif ($src[$i] === '}') {
			$depth--;

			if ($depth === 0) {
				return substr($src, $start, $i - $start + 1);
			}
		}
	}

	expect(false)->toBeTrue("$fn() is unbalanced");
}

test('the lockout counter is incremented atomically in SQL', function () use ($authSrc) {
	$body = _auth_fn_body($authSrc, 'auth_process_lockout');

	// atomic increment, then read the authoritative value back for the lock check
	expect($body)->toContain('failed_attempts = failed_attempts + 1');
	// no PHP-side read-modify-write of the counter
	expect($body)->not->toContain("intval(\$user['failed_attempts']) + 1");
	expect($body)->not->toContain('failed_attempts = ?');
});

test('an unknown username costs one check at the cost used for new local passwords', function () {
	// The probe runs LocalAuthLoginProvider::verifyCredential() in its own
	// process and records the cost of every hash it is asked to check.
	$probe   = dirname(__DIR__) . '/fixtures/AuthProviderHardeningProbe.php';
	$missing = cacti_test_isolated_probe($probe, ['missing']);

	expect($missing['verifications'])->toBe(1)
		->and($missing['costs'])->toBe([password_get_info(compat_password_hash('x', PASSWORD_DEFAULT))['options']['cost']]);
});

test('the throw-away hash is bcrypt at the running PHP\'s default cost', function () {
	$hash = auth_throwaway_password_hash();
	$info = password_get_info($hash);

	// PASSWORD_DEFAULT is bcrypt; its default cost rose from 10 to 12 in PHP 8.4.
	expect(PASSWORD_DEFAULT)->toBe(PASSWORD_BCRYPT)
		->and($info['algoName'])->toBe('bcrypt')
		->and($info['options']['cost'])->toBe(password_get_info(password_hash('x', PASSWORD_DEFAULT))['options']['cost'])
		->and(auth_throwaway_password_hash())->toBe($hash)
		->and(password_verify('anything at all', $hash))->toBeFalse();
});
