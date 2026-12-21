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

require_once dirname(__DIR__, 3) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/include/global.php';
require_once dirname(__DIR__, 4) . '/lib/auth.php';

/*
 * is_tree_allowed() answers for one tree what get_allowed_trees() answers for
 * the list: the user's own policy or any one of the user's groups may grant
 * the tree, each judged with its own exceptions. It is a permission answer
 * only. Tree management asks it about unpublished trees too, so the functions
 * that show trees apply the published state themselves.
 */

beforeEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->previous_session = $_SESSION ?? null;

	$this->conn = new FakeMySQLPDO();
	$this->conn->sqliteCreateFunction('FROM_UNIXTIME', fn (int $time) : string => gmdate('Y-m-d H:i:s', $time));
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, policy_trees INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, policy_trees INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_row_cache (user_id INTEGER, class TEXT, hash TEXT, total_rows INTEGER, time TEXT, PRIMARY KEY (user_id, class, hash))');
	$this->conn->exec('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT)');
	$this->conn->exec("INSERT INTO graph_tree VALUES (9, 'Published', 'on')");
	$this->conn->exec("INSERT INTO graph_tree VALUES (10, 'Unpublished', '')");
	$this->conn->exec("INSERT INTO user_auth VALUES (5, 'viewer', 2)");
	$this->conn->exec("INSERT INTO user_auth VALUES (6, 'other', 1)");

	$this->previous_db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;

	$_SESSION = [SESS_USER_ID => 5];
});

afterEach(function () {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	if ($this->previous_session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->previous_session;
	}

	if ($this->previous_db === null) {
		unset($database_sessions["$database_hostname:$database_port:$database_default"]);
	} else {
		$database_sessions["$database_hostname:$database_port:$database_default"] = $this->previous_db;
	}
});

/**
 * Tell whether the published tree list for a user contains a tree.
 *
 * @param int $tree_id The tree to look for.
 * @param int $user_id The user the list is for.
 *
 * @return bool True when the tree is listed.
 */
function tree_scope_listed(int $tree_id, int $user_id) : bool {
	$total = 0;

	return in_array($tree_id, array_map(intval(...), array_column(get_allowed_trees(false, false, '', 'name', '', $total, $user_id), 'id')), true);
}

test('the single tree answer matches the tree list for every policy combination', function () {
	$differences = [];

	foreach ([1, 2] as $user_policy) {
		foreach ([false, true] as $user_exception) {
			foreach ([1, 2] as $first_policy) {
				foreach ([0, 2, 3] as $first_type) {
					foreach ([1, 2] as $second_policy) {
						foreach ([0, 2, 3] as $second_type) {
							foreach (['user_auth_perms', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms'] as $table) {
								$this->conn->exec("DELETE FROM $table");
							}

							$this->conn->exec("UPDATE user_auth SET policy_trees = $user_policy WHERE id = 5");
							$this->conn->exec("INSERT INTO user_auth_group VALUES (1, 'on', $first_policy), (2, 'on', $second_policy)");
							$this->conn->exec('INSERT INTO user_auth_group_members VALUES (1, 5), (2, 5)');

							if ($user_exception) {
								$this->conn->exec('INSERT INTO user_auth_perms VALUES (5, 9, 2)');
							}

							foreach ([1 => $first_type, 2 => $second_type] as $group => $type) {
								if ($type > 0) {
									$this->conn->exec("INSERT INTO user_auth_group_perms VALUES ($group, 9, $type)");
								}
							}

							$_SESSION = [SESS_USER_ID => 5];

							if (is_tree_allowed(9) !== tree_scope_listed(9, 5)) {
								$differences[] = "$user_policy/" . (int) $user_exception . " $first_policy/$first_type $second_policy/$second_type";
							}
						}
					}
				}
			}
		}
	}

	expect($differences)->toBe([]);
});

test('a group exception of another object type does not grant the tree', function () {
	$this->conn->exec("INSERT INTO user_auth_group VALUES (1, 'on', 2)");
	$this->conn->exec('INSERT INTO user_auth_group_members VALUES (1, 5)');
	$this->conn->exec('INSERT INTO user_auth_group_perms VALUES (1, 9, 3)');

	expect(is_tree_allowed(9))->toBeFalse();
});

test('a disabled group does not grant the tree', function () {
	$this->conn->exec("INSERT INTO user_auth_group VALUES (1, '', 1)");
	$this->conn->exec('INSERT INTO user_auth_group_members VALUES (1, 5)');

	expect(is_tree_allowed(9))->toBeFalse();
});

test('an unpublished tree stays manageable but is not listed for a viewer', function () {
	expect(is_tree_allowed(10, 6))->toBeTrue()
		->and(tree_scope_listed(10, 6))->toBeFalse()
		->and(tree_scope_listed(9, 6))->toBeTrue();

	// no content is read for it either
	$total = 0;
	expect(get_allowed_tree_content(10, 0, '', '', '', $total, 6))->toBe([]);
});

test('the answer for one user is not reused for another', function () {
	expect(is_tree_allowed(9, 6))->toBeTrue()
		->and(is_tree_allowed(9))->toBeFalse()
		->and(is_tree_allowed(9, 6))->toBeTrue()
		->and($_SESSION[SESS_TREE_PERMS])->toBe([9 => false]);
});

test('a check without a signed-in user is refused and not remembered', function () {
	$_SESSION = [];

	expect(is_tree_allowed(9))->toBeFalse()
		->and($_SESSION)->toBe([]);
});

test('the signed-in user\'s answer is remembered', function () {
	$_SESSION = [SESS_USER_ID => 5, SESS_TREE_PERMS => [9 => true]];

	expect(is_tree_allowed(9))->toBeTrue()
		->and(is_tree_allowed(9, 5))->toBeTrue();
});
