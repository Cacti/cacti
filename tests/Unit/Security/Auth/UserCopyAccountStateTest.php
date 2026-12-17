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
 */

namespace UserCopyAccountStateTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

beforeAll(function () : void {
	// Start request coverage before the source slice loads so its lines are credited to lib/auth.php.
	require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', 'user_copy', __NAMESPACE__);
});

function input_validate_input_number($value, $variable = '') : void {
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function raise_message($id) : void {
}

function cacti_log($message, $output = false, $environ = '', $level = 0) : void {
}

function compat_password_hash($password, $algo, $options = []) : string {
	return 'placeholder-hash';
}

function db_fetch_row_prepared($sql, $params = []) {
	foreach ($GLOBALS['user_copy_state']['user_auth'] as $row) {
		if ($row['username'] === $params[0] && $row['realm'] === $params[1]) {
			return $row;
		}
	}

	return [];
}

function db_fetch_assoc_prepared($sql, $params = []) : array {
	preg_match('/FROM (\w+)/', $sql, $table);

	return array_values(array_filter($GLOBALS['user_copy_state'][$table[1]] ?? [], static fn ($row) => $row['user_id'] === $params[0]));
}

function db_execute_prepared($sql, $params = []) : bool {
	if (preg_match('/^DELETE FROM (\w+) WHERE user_id = \?$/', trim($sql), $table)) {
		$rows = &$GLOBALS['user_copy_state'][$table[1]];
		$rows = array_values(array_filter($rows ?? [], static fn ($row) => $row['user_id'] !== $params[0]));
	}

	return true;
}

function db_execute($sql) : bool {
	if (preg_match('/INSERT IGNORE INTO user_auth_group_members\s+\(user_id, group_id\) VALUES (.*)$/s', $sql, $values)) {
		preg_match_all('/\((\d+), (\d+)\)/', $values[1], $pairs, PREG_SET_ORDER);

		foreach ($pairs as $pair) {
			$row = ['group_id' => (int) $pair[2], 'user_id' => (int) $pair[1]];

			if (!in_array($row, $GLOBALS['user_copy_state']['user_auth_group_members'], true)) {
				$GLOBALS['user_copy_state']['user_auth_group_members'][] = $row;
			}
		}
	}

	return true;
}

function sql_save($row, $table, $keys = 'id', $autoinc = true) {
	if ($table !== 'user_auth') {
		$GLOBALS['user_copy_state'][$table][] = $row;

		return 1;
	}

	$row['id']                                           = $row['id'] ?: 99;
	$GLOBALS['user_copy_state']['user_auth'][$row['id']] = $row;

	return $row['id'];
}

function api_plugin_hook_function($name, $data = []) {
	return $data;
}

function reset_user_perms($id) : void {
}

/** @return array<string, mixed> */
function account(int $id, string $username, array $state = []) : array {
	return $state + [
		'id'                   => $id,
		'username'             => $username,
		'password'             => 'hash-of-' . $username,
		'realm'                => 0,
		'full_name'            => $username,
		'email_address'        => '',
		'must_change_password' => '',
		'enabled'              => 'on',
		'policy_graphs'        => 1,
		'lastchange'           => -1,
		'lastlogin'            => -1,
		'password_history'     => '-1',
		'locked'               => '',
		'failed_attempts'      => 0,
		'lastfail'             => 0,
		'reset_perms'          => 0,
		'tfa_enabled'          => '',
		'tfa_secret'           => '',
	];
}

/** @return list<int> */
function groups_of(int $user_id) : array {
	$groups = array_column(array_filter($GLOBALS['user_copy_state']['user_auth_group_members'], static fn ($row) => $row['user_id'] === $user_id), 'group_id');
	sort($groups);

	return $groups;
}

// Globals these tests write that CactiTestCase does not restore by itself.
beforeEach(function () : void {
	$this->saveGlobals('user_copy_state');
});

beforeEach(function () : void {
	$GLOBALS['user_copy_state'] = [
		'user_auth' => [
			3 => account(3, 'template', ['policy_graphs' => 2]),
			7 => account(7, 'existing', [
				'lastchange'       => 1690000000,
				'lastlogin'        => 1695000000,
				'password_history' => 'existing-history',
				'locked'           => 'on',
				'failed_attempts'  => 5,
				'lastfail'         => 1700000000,
				'tfa_enabled'      => 'on',
				'tfa_secret'       => 'EXISTINGSECRET',
			]),
			8 => account(8, 'enrolled-template', [
				'lastchange'       => 1600000000,
				'lastlogin'        => 1600000001,
				'password_history' => 'template-history',
				'locked'           => 'on',
				'failed_attempts'  => 4,
				'lastfail'         => 1700000001,
				'tfa_enabled'      => 'on',
				'tfa_secret'       => 'TEMPLATESECRET',
			]),
		],
		'user_auth_group_members' => [
			['group_id' => 2, 'user_id' => 3],
			['group_id' => 5, 'user_id' => 7],
			['group_id' => 6, 'user_id' => 7],
			['group_id' => 5, 'user_id' => 11],
		],
		'user_auth_perms' => [],
		'user_auth_realm' => [['realm_id' => 15, 'user_id' => 7], ['realm_id' => 7, 'user_id' => 3]],
		'settings_user'   => [],
		'settings_tree'   => [],
	];
});

test('a copy over an existing account leaves it with the group memberships of the template only', function () : void {
	expect(user_copy('template', 'existing', 0, 0, true))->toBe(7)
		->and(groups_of(7))->toBe([2])
		->and(groups_of(3))->toBe([2])
		->and(groups_of(11))->toBe([5]);
});

test('a copy of an account onto itself leaves its group memberships alone', function () : void {
	user_copy('template', 'template', 0, 0, true);

	expect(groups_of(3))->toBe([2]);
});

test('a copy over an existing account keeps that account\'s second factor, lock state, password history and activity dates', function () : void {
	user_copy('template', 'existing', 0, 0, true);

	$existing = $GLOBALS['user_copy_state']['user_auth'][7];

	expect(array_intersect_key($existing, array_flip(['tfa_enabled', 'tfa_secret', 'locked', 'failed_attempts', 'lastfail', 'password_history', 'lastchange', 'lastlogin'])))->toBe([
		'lastchange'       => 1690000000,
		'lastlogin'        => 1695000000,
		'password_history' => 'existing-history',
		'locked'           => 'on',
		'failed_attempts'  => 5,
		'lastfail'         => 1700000000,
		'tfa_enabled'      => 'on',
		'tfa_secret'       => 'EXISTINGSECRET',
	])
		// the template's settings still arrive
		->and($existing['policy_graphs'])->toBe(2);
});

test('a new account does not inherit the template\'s second factor, lock state or password history', function () : void {
	expect(user_copy('enrolled-template', 'fresh'))->toBe(99);

	$fresh = $GLOBALS['user_copy_state']['user_auth'][99];

	expect(array_intersect_key($fresh, array_flip(['tfa_enabled', 'tfa_secret', 'locked', 'failed_attempts', 'lastfail', 'password_history', 'lastchange', 'lastlogin'])))->toBe([
		'lastchange'       => -1,
		'lastlogin'        => -1,
		'password_history' => '-1',
		'locked'           => '',
		'failed_attempts'  => 0,
		'lastfail'         => 0,
		'tfa_enabled'      => '',
		'tfa_secret'       => '',
	]);
});

test('a caller can still set those columns for a new account through the override', function () : void {
	user_copy('enrolled-template', 'fresh', 0, 0, false, ['locked' => 'on']);

	expect($GLOBALS['user_copy_state']['user_auth'][99]['locked'])->toBe('on');
});

afterEach(function () : void {
	$this->restoreGlobals();
});
