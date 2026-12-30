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
 * Auto Unlock ends a lock that failed sign-ins caused. A lock that an
 * administrator set in User Management stays until an administrator clears it.
 * tests/fixtures/Core/AdministratorLockProbe.php runs the unchanged save handler,
 * lockout functions and local sign-in. Lock Accounts is 3, Auto Unlock 30 minutes.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function administrator_lock_probe(array $steps, array $user = [], array $options = []) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AdministratorLockProbe.php',
		[json_encode(['user' => $user, 'options' => $options, 'steps' => $steps], JSON_THROW_ON_ERROR)]);
}

const THREE_WRONG_PASSWORDS = [['signin', 'wrong'], ['signin', 'wrong'], ['signin', 'wrong']];

test('an administrator lock stays after the unlock time', function (array $before) {
	$result = administrator_lock_probe([...$before, ['lock'], ['wait', 90000], ['signin', 'right']]);

	expect(end($result['signins']))->toBeFalse()
		->and($result['locked'])->toBe('on')
		->and($result['failed_attempts'])->toBe(0)
		->and($result['lastfail'])->toBe(0);
})->with([
	'no failed sign-in'                   => [[]],
	'a recent failed sign-in'             => [[['signin', 'wrong']]],
	'an old failed sign-in'               => [[['signin', 'wrong'], ['wait', 90000]]],
	'an earlier lockout that was cleared' => [[...THREE_WRONG_PASSWORDS, ['unlock']]],
]);

test('a lock stored without a failed sign-in stays', function () {
	$result = administrator_lock_probe([['signin', 'right'], ['save'], ['signin', 'right']], ['locked' => 'on']);

	expect($result['signins'])->toBe([false, false])->and($result['locked'])->toBe('on');
});

test('an administrator can clear the lock', function () {
	$result = administrator_lock_probe([['lock'], ['signin', 'right'], ['unlock'], ['signin', 'right']]);

	expect($result['signins'])->toBe([false, true])->and($result['locked'])->toBe('');
});

test('a lock from failed sign-ins ends after the unlock time', function (array $between) {
	$early = administrator_lock_probe([...THREE_WRONG_PASSWORDS, ...$between, ['wait', 1700], ['signin', 'right']]);
	$late  = administrator_lock_probe([...THREE_WRONG_PASSWORDS, ...$between, ['wait', 1900], ['signin', 'right']]);

	expect($early['signins'])->toBe([false, false, false, false])
		->and($early['locked'])->toBe('on')
		->and($early['failed_attempts'])->toBe(3)
		->and($late['signins'])->toBe([false, false, false, true])
		->and($late['locked'])->toBe('')
		->and($late['failed_attempts'])->toBe(0)
		->and($late['lastfail'])->toBe(0);
})->with([
	'left alone'                                  => [[]],
	'account saved by an administrator meanwhile' => [[['save']]],
]);

test('a lock from failed sign-ins ends after Lock Accounts is raised', function () {
	$result = administrator_lock_probe([['signin', 'right']], ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time() - 1900], ['secpass_lockfailed' => '10']);

	expect($result['signins'])->toBe([true])->and($result['locked'])->toBe('');
});

test('no lock ends on its own while Auto Unlock is disabled', function (array $lock) {
	$result = administrator_lock_probe([...$lock, ['wait', 90000], ['signin', 'right']], [], ['secpass_unlocktime' => '0']);

	expect(end($result['signins']))->toBeFalse()->and($result['locked'])->toBe('on');
})->with([
	'failed sign-ins' => [THREE_WRONG_PASSWORDS],
	'administrator'   => [[['lock']]],
]);

test('a sign-in that is still being checked does not give an administrator lock an end', function (string $password) {
	$result = administrator_lock_probe([['signin', 'wrong'], ['signin-during-lock', $password], ['wait', 90000], ['signin', 'right']]);

	expect(end($result['signins']))->toBeFalse()
		->and($result['locked'])->toBe('on')
		->and($result['failed_attempts'])->toBe(0)
		->and($result['lastfail'])->toBe(0);
})->with(['wrong password' => ['wrong'], 'right password' => ['right']]);

test('a failed LDAP or domain sign-in to a disabled account does not give an administrator lock an end', function () {
	$result = administrator_lock_probe([['directory-failure'], ['enable'], ['wait', 90000], ['signin', 'right']], ['enabled' => '', 'locked' => 'on']);

	expect($result['signins'])->toBe([false])
		->and($result['locked'])->toBe('on')
		->and($result['lastfail'])->toBe(0);
});

test('a sign-in that ends while failed sign-ins lock the account leaves that lock its end', function () {
	$result = administrator_lock_probe([['signin', 'wrong'], ['signin-during-lockout', 'right'], ['wait', 1900], ['signin', 'right']]);

	expect(end($result['signins']))->toBeTrue()->and($result['locked'])->toBe('');
});
