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
 * A copy onto an existing account replaces that account's rights with the
 * template's, group memberships included, and leaves the account's own
 * sign-in state alone.  A copy to a new account starts that state afresh.
 * The database is a set of arrays that understands the statements
 * user_copy() issues, so the assertions are on the rows left behind.
 * tests/fixtures/Core/UserCopyAccountStateProbe.php runs the unchanged user_copy().
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/** @return array{result: int, state: array<string, array<int, array<string, mixed>>>} */
function user_copy_probe(...$arguments) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/UserCopyAccountStateProbe.php', [json_encode($arguments)]);
}

/** @return list<int> */
function user_copy_groups_of(array $copy, int $user_id) : array {
	$groups = array_column(array_filter($copy['state']['user_auth_group_members'], static fn ($row) => $row['user_id'] === $user_id), 'group_id');
	sort($groups);

	return $groups;
}

test('a copy over an existing account leaves it with the group memberships of the template only', function () : void {
	$copy = user_copy_probe('template', 'existing', 0, 0, true);

	expect($copy['result'])->toBe(7)
		->and(user_copy_groups_of($copy, 7))->toBe([2])
		->and(user_copy_groups_of($copy, 3))->toBe([2])
		->and(user_copy_groups_of($copy, 11))->toBe([5]);
});

test('a copy of an account onto itself leaves its group memberships alone', function () : void {
	expect(user_copy_groups_of(user_copy_probe('template', 'template', 0, 0, true), 3))->toBe([2]);
});

test('a copy of an account onto itself keeps its realms', function () : void {
	$copy = user_copy_probe('template', 'template', 0, 0, true);

	expect($copy['result'])->toBe(3)
		->and(array_values(array_filter($copy['state']['user_auth_realm'], static fn ($row) => $row['user_id'] === 3)))->toBe([['realm_id' => 7, 'user_id' => 3]]);
});

test('a copy over an existing account keeps that account\'s lock state and password history', function () : void {
	$existing = user_copy_probe('template', 'existing', 0, 0, true)['state']['user_auth'][7];

	expect(array_intersect_key($existing, array_flip(['locked', 'failed_attempts', 'lastfail', 'password_history', 'lastchange', 'lastlogin'])))->toBe([
		'lastchange'       => 1690000000,
		'lastlogin'        => 1695000000,
		'password_history' => 'existing-history',
		'locked'           => 'on',
		'failed_attempts'  => 5,
		'lastfail'         => 1700000000,
	])
		// the template's settings still arrive
		->and($existing['policy_graphs'])->toBe(2);
});

test('a new account does not inherit the template\'s lock state or password history', function () : void {
	$copy = user_copy_probe('locked-template', 'fresh');

	expect($copy['result'])->toBe(99);

	$fresh = $copy['state']['user_auth'][99];

	expect(array_intersect_key($fresh, array_flip(['locked', 'failed_attempts', 'lastfail', 'password_history', 'lastchange', 'lastlogin'])))->toBe([
		'lastchange'       => -1,
		'lastlogin'        => -1,
		'password_history' => '-1',
		'locked'           => '',
		'failed_attempts'  => 0,
		'lastfail'         => 0,
	]);
});

test('a caller can still set those columns for a new account through the override', function () : void {
	expect(user_copy_probe('locked-template', 'fresh', 0, 0, false, ['locked' => 'on'])['state']['user_auth'][99]['locked'])->toBe('on');
});
