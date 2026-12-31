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

test('failed sign-ins cleared while they lock the account leave no lock without an end', function (string $order) {
	$result = administrator_lock_probe([['clear-at-lock', $order]], ['failed_attempts' => 2, 'lastfail' => time() - 1900]);

	expect([$result['locked'], $result['failed_attempts'], $result['lastfail']])->toBe(['', 0, 0])
		->and($result['log'])->not->toContain('Account is locked out');
})->with(['before the lock is stored' => ['before'], 'after the lock is stored' => ['after']]);

test('a sign-in that succeeds while failed sign-ins lock the account leaves no lock without an end', function () {
	$user   = ['failed_attempts' => 2, 'lastfail' => time() - 60];
	$before = administrator_lock_probe([['signin-at-lock', 'before']], $user);
	$after  = administrator_lock_probe([['signin-at-lock', 'after']], $user);

	expect([$before['locked'], $before['failed_attempts'], $before['lastfail']])->toBe(['', 0, 0])
		->and($before['log'])->not->toContain('Account is locked out')
		->and([$after['locked'], $after['failed_attempts']])->toBe(['on', 3])
		->and($after['lastfail'])->toBeGreaterThan(0)
		->and($after['log'])->toContain('Account is locked out');
});

test('the log tells a counted failed sign-in from one to a locked account', function () {
	$counted = administrator_lock_probe(THREE_WRONG_PASSWORDS);
	$locked  = administrator_lock_probe([['signin-during-lock', 'wrong']]);
	$late    = administrator_lock_probe([['lock-at-count']]);

	expect($counted['log'])->toContain('incrementing lockout (3 of 3)')->toContain('Account is locked out')
		->and($locked['log'])->toContain('Account is locked out')->not->toContain('incrementing lockout')
		->and($late['log'])->toContain('Account is locked out')->not->toContain('incrementing lockout');
});

test('an administrator lock stays when failed sign-ins locked the account after the form was opened', function () {
	$steps  = [['open'], ...THREE_WRONG_PASSWORDS, ['submit', ['locked' => 'on']]];
	$saved  = administrator_lock_probe($steps);
	$result = administrator_lock_probe([...$steps, ['wait', 90000], ['signin', 'right']]);

	expect($saved['log'])->toContain('operator: locked')->toContain('sessions ended')
		->and(end($result['signins']))->toBeFalse()
		->and([$result['locked'], $result['failed_attempts'], $result['lastfail']])->toBe(['on', 0, 0]);
});

test('saving another field keeps the lock state that changed after the form was opened', function () {
	$expired = administrator_lock_probe([...THREE_WRONG_PASSWORDS, ['open'], ['wait', 1900], ['signin', 'right'], ['submit', ['full_name' => 'Operator']], ['signin', 'right']]);
	$locked  = administrator_lock_probe([['open'], ...THREE_WRONG_PASSWORDS, ['submit', ['full_name' => 'Operator']], ['signin', 'right'], ['wait', 1900], ['signin', 'right']]);

	expect($expired['signins'])->toBe([false, false, false, true, true])
		->and($expired['locked'])->toBe('')
		->and($locked['signins'])->toBe([false, false, false, false, true]);
});

test('a lock that ends while another field is being saved stays ended', function () {
	$result = administrator_lock_probe([['save-during-unlock']], ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time() - 1900]);

	expect($result['locked'])->toBe('');
});

test('a form without a valid shown lock state is compared with the stored one', function (mixed $shown) {
	$kept   = administrator_lock_probe([...THREE_WRONG_PASSWORDS, ['open'], ['submit', ['locked_shown' => $shown]], ['wait', 1900], ['signin', 'right']]);
	$set    = administrator_lock_probe([['signin', 'wrong'], ['open'], ['submit', ['locked' => 'on', 'locked_shown' => $shown]], ['wait', 90000], ['signin', 'right']]);
	$lifted = administrator_lock_probe([['lock'], ['open'], ['submit', ['locked' => null, 'locked_shown' => $shown]], ['signin', 'right']]);

	expect(end($kept['signins']))->toBeTrue()
		->and(end($set['signins']))->toBeFalse()
		->and(end($lifted['signins']))->toBeTrue();
})->with(['missing' => [null], 'unknown value' => ['1'], 'array' => [['on']]]);

test('the form sends the lock state it shows', function (array $steps, array $form) {
	expect(administrator_lock_probe($steps)['form'])->toEqual($form);
})->with([
	'locked account'                             => [[['lock'], ['open']], ['locked' => 'on', 'locked_shown' => 'on']],
	'unlocked account'                           => [[['open']], ['locked_shown' => '']],
	'Locked ticked and saved'                    => [[['open'], ['submit', ['locked' => 'on']]], ['locked' => 'on', 'locked_shown' => 'on']],
	'Locked ticked and refused'                  => [[['open'], ...THREE_WRONG_PASSWORDS, ['refused', ['locked' => 'on']]], ['locked' => 'on', 'locked_shown' => '']],
	'other field refused, locked meanwhile'      => [[['open'], ...THREE_WRONG_PASSWORDS, ['refused', []]], ['locked' => 'on', 'locked_shown' => 'on']],
]);

test('an administrator lock stays when the first save was refused', function () {
	$result = administrator_lock_probe([['open'], ...THREE_WRONG_PASSWORDS, ['refused', ['locked' => 'on']], ['submit', []]]);

	expect([$result['locked'], $result['failed_attempts'], $result['lastfail']])->toBe(['on', 0, 0]);
});

test('saving another field after locking the account does not lock it again', function () {
	$lock    = [['open'], ['submit', ['locked' => 'on']]];
	$again   = administrator_lock_probe([...$lock, ['submit', ['full_name' => 'Operator']]]);
	$cleared = administrator_lock_probe([...$lock, ['unlock'], ['submit', ['full_name' => 'Operator']]]);

	expect($again['log'])->toContain('operator: edited')->not->toContain('operator: locked')
		->and($again['locked'])->toBe('on')
		->and($cleared['log'])->not->toContain('operator: locked')
		->and($cleared['locked'])->toBe('');
});

test('saving twice after a lock ended does not lock the account', function () {
	$result = administrator_lock_probe([...THREE_WRONG_PASSWORDS, ['open'], ['wait', 1900], ['signin', 'right'], ['submit', ['full_name' => 'One']], ['submit', ['full_name' => 'Two']]]);

	expect($result['locked'])->toBe('')->and($result['form'])->toBe(['locked_shown' => '']);
});

test('a lock that a plugin sets while the account is saved is stored', function () {
	$result = administrator_lock_probe([['open'], ['submit', ['full_name' => 'Operator']]], [], ['plugin_locked' => 'on']);

	expect($result['locked'])->toBe('on')->and($result['log'])->toContain('operator: locked');
});

test('a failed LDAP or domain sign-in to a locked account is not logged as counted', function () {
	$result = administrator_lock_probe([['directory-failure']], ['locked' => 'on', 'failed_attempts' => 3, 'lastfail' => time()]);

	expect($result['log'])->toContain('Account is locked out')->not->toContain('incrementing lockout')
		->and($result['failed_attempts'])->toBe(3);
});
