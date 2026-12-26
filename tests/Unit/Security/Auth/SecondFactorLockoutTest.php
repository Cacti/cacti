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

require_once dirname(__DIR__,3) . '/Helpers/IsolatedProbe.php';
test('second-factor checks use the actual account realm and lockout state', function ($mode,$authenticated,$checks,$locked,$attempts) {
	$r = cacti_test_isolated_probe(dirname(__DIR__,3) . '/Fixtures/AuthSecondFactorProbe.php',[$mode]);
	expect($r['authenticated'])->toBe($authenticated)->and($r['token_checks'])->toBe($checks);
	expect($r['user']['locked'])->toBe($locked)->and($r['user']['failed_attempts'])->toBe($attempts);
})->with([
	['valid', true, 1, '', 1], ['invalid', false, 1, 'on', 2], ['locked', false, 0, 'on', 1], ['expired', true, 1, '', 0],
	['external-valid', true, 1, '', 1], ['external-invalid', false, 1, 'on', 2], ['external-locked', false, 0, 'on', 1], ['external-expired', true, 1, '', 0],
]);
test('a token submitted while locked reports the lockout and leaves the unlock timer alone', function ($mode) {
	$r = cacti_test_isolated_probe(dirname(__DIR__,3) . '/Fixtures/AuthSecondFactorProbe.php',[$mode]);
	expect($r['message'])->toBe('Your account has been locked.  Please contact your Administrator.');
	expect($r['user']['failed_attempts'])->toBe(1)->and($r['user']['lastfail'])->toBe($r['user']['lastfail_before']);
})->with(['locked', 'external-locked']);
test('a wrong token reports a failed verification', function () {
	$r = cacti_test_isolated_probe(dirname(__DIR__,3) . '/Fixtures/AuthSecondFactorProbe.php',['invalid']);
	expect($r['message'])->toBe('Failed to verify token');
});
test('no code and no remembered code signs in an account without an enrolled secret', function () {
	$probe = dirname(__DIR__,3) . '/Fixtures/AuthSecondFactorProbe.php';
	$code  = cacti_test_isolated_probe($probe, ['unenrolled']);

	expect($code['authenticated'])->toBeFalse()->and($code['token_checks'])->toBe(0);
	expect($code['message'])->toBe('Failed to verify token')->and($code['user']['failed_attempts'])->toBe(2);
	expect(implode("\n", $code['logged']))->toContain('has no enrolled 2FA secret');

	expect(cacti_test_isolated_probe($probe, ['unenrolled-cookie'])['authenticated'])->toBeFalse()
		->and(cacti_test_isolated_probe($probe, ['cookie'])['authenticated'])->toBeTrue();
});
test('a missing second-factor account cannot authenticate', function () {
	$r = cacti_test_isolated_probe(dirname(__DIR__,3) . '/Fixtures/AuthSecondFactorProbe.php',['missing']);
	expect($r['authenticated'])->toBeFalse()->and($r['user'])->toBeFalse()->and($r['token_checks'])->toBe(0);
});

test('second-factor submissions reject non-POST and invalid-token requests before changing account state', function ($mode, $status) {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', [$mode]);
	expect($r['status'])->toBe($status)->and($r['authenticated'])->toBeFalse()->and($r['token_checks'])->toBe(0);
	expect($r['user']['failed_attempts'])->toBe(1)->and($r['user']['locked'])->toBe('');
})->with([['get', 405], ['tokenless', 403]]);

test('verification shares the account retry budget across sessions and workers behind a single proxy', function () {
	$database = tempnam(sys_get_temp_dir(), 'cacti-mfa-');
	$probe    = dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php';
	$request  = static fn (string $mode, int $id) => cacti_test_isolated_probe($probe, [$mode, $database, (string) $id]);

	try {
		expect($request('enroll-invalid', 1)['enrollment']['status'])->toBe(301);
		expect($request('invalid', 1)['user']['locked'])->toBe('on');
		$blocked = $request('enroll-valid', 1);
		expect($blocked['enrollment']['status'])->toBe(429)->and($blocked['token_checks'])->toBe(0);
		expect($request('valid', 1)['authenticated'])->toBeFalse();
		expect($request('enroll-valid', 2)['enrollment']['status'])->toBe(200);
		expect($request('valid', 2)['authenticated'])->toBeTrue();

		$db = new PDO('sqlite:' . $database);
		$db->prepare('UPDATE user_auth SET lastfail = ? WHERE id = 1')->execute([time() - 120]);
		expect($request('enroll-valid', 1)['enrollment']['status'])->toBe(200);
		expect($request('valid', 1)['user']['failed_attempts'])->toBe(0);
	} finally {
		unlink($database);
	}
});

test('a throttled token is refused without being checked or counted toward the lockout', function () {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['throttled']);
	expect($r['authenticated'])->toBeFalse()->and($r['token_checks'])->toBe(0)->and($r['message'])->toBe('Failed to verify token');
	expect($r['user']['failed_attempts'])->toBe(1)->and($r['user']['locked'])->toBe('');
});

test('a verified token clears the account throttling count and a wrong one keeps it', function () {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['valid'])['account_counted'])->toBeFalse()
		->and(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['invalid'])['account_counted'])->toBeTrue();
});

test('a throttled enrolment code is refused with the generic message', function () {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['enroll-throttled']);
	expect($r['enrollment'])->toBe(['status' => 429, 'text' => 'ERROR: Code was not verified, please try again'])->and($r['token_checks'])->toBe(0);
});

test('second factor codes for one account are counted across addresses', function () {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['throttled-anywhere']);
	expect($r['authenticated'])->toBeFalse()->and($r['token_checks'])->toBe(0)->and($r['message'])->toBe('Failed to verify token');
});

test('a verified code clears the account counts, including the one across addresses', function () {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['valid']);
	expect($r['account_counted'])->toBeFalse()->and($r['user_counted'])->toBeFalse();
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/AuthSecondFactorProbe.php', ['invalid'])['user_counted'])->toBeTrue();
});
