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
 * is_tree_allowed() answers for one tree what get_allowed_trees() answers for
 * the list: the user's own policy or any one of the user's groups may grant
 * the tree, each judged with its own exceptions. It is a permission answer
 * only. Tree management asks it about unpublished trees too, so the functions
 * that show trees apply the published state themselves.
 */

namespace TreePermissionScopeTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

foreach (['is_tree_allowed', 'auth_tree_permitted', 'auth_check_perms', 'get_allowed_trees'] as $function) {
	if (str_contains((string) file_get_contents(dirname(__DIR__, 4) . '/lib/auth.php'), 'function ' . $function . '(')) {
		cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
	}
}

function read_config_option(string $name) : mixed {
	return $name == 'auth_method' ? $GLOBALS['tree_scope_auth_method'] : '';
}

function auth_valid_user(mixed $user_id) : bool {
	return true;
}

function get_total_row_data(mixed $user_id, string $sql, array $params, string $type) : int {
	return 0;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['tree_scope_queries']++;

	$statement = $GLOBALS['tree_scope_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_assoc(string $sql) : array {
	return db_fetch_assoc_prepared($sql);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return db_fetch_assoc_prepared($sql, $params)[0] ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return array_values(db_fetch_row_prepared($sql, $params))[0] ?? false;
}

beforeEach(function () : void {
	$this->previous_session = $_SESSION ?? null;

	$this->db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
	$this->db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, policy_trees INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, enabled TEXT, policy_trees INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->db->exec('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT)');
	$this->db->exec("INSERT INTO graph_tree VALUES (9, 'Published', 'on'), (10, 'Unpublished', '')");
	$this->db->exec("INSERT INTO user_auth VALUES (5, 'viewer', 2), (6, 'other', 1)");

	$GLOBALS['tree_scope_db']          = $this->db;
	$GLOBALS['tree_scope_queries']     = 0;
	$GLOBALS['tree_scope_auth_method'] = 1;

	// the database layer returns ids as text, so the session holds text too
	$_SESSION = ['sess_user_id' => '5'];
});

afterEach(function () : void {
	if ($this->previous_session === null) {
		unset($_SESSION);
	} else {
		$_SESSION = $this->previous_session;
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

	return in_array($tree_id, array_map('intval', array_column(get_allowed_trees(false, false, '', 'name', '', $total, $user_id), 'id')), true);
}

test('the single tree answer matches the tree list for every policy combination', function () : void {
	$differences = [];

	foreach ([1, 2] as $user_policy) {
		foreach ([false, true] as $user_exception) {
			foreach ([1, 2] as $first_policy) {
				foreach ([0, 2, 3] as $first_type) {
					foreach ([1, 2] as $second_policy) {
						foreach ([0, 2, 3] as $second_type) {
							foreach (['user_auth_perms', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms'] as $table) {
								$this->db->exec("DELETE FROM $table");
							}

							$this->db->exec("UPDATE user_auth SET policy_trees = $user_policy WHERE id = 5");
							$this->db->exec("INSERT INTO user_auth_group VALUES (1, 'on', $first_policy), (2, 'on', $second_policy)");
							$this->db->exec('INSERT INTO user_auth_group_members VALUES (1, 5), (2, 5)');

							if ($user_exception) {
								$this->db->exec('INSERT INTO user_auth_perms VALUES (5, 9, 2)');
							}

							foreach ([1 => $first_type, 2 => $second_type] as $group => $type) {
								if ($type > 0) {
									$this->db->exec("INSERT INTO user_auth_group_perms VALUES ($group, 9, $type)");
								}
							}

							$_SESSION = ['sess_user_id' => '5'];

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

test('a group exception of another object type does not grant the tree', function () : void {
	$this->db->exec("INSERT INTO user_auth_group VALUES (1, 'on', 2)");
	$this->db->exec('INSERT INTO user_auth_group_members VALUES (1, 5)');
	$this->db->exec('INSERT INTO user_auth_group_perms VALUES (1, 9, 3)');

	expect(is_tree_allowed(9))->toBeFalse();
});

test('a disabled group does not grant the tree', function () : void {
	$this->db->exec("INSERT INTO user_auth_group VALUES (1, '', 1)");
	$this->db->exec('INSERT INTO user_auth_group_members VALUES (1, 5)');

	expect(is_tree_allowed(9))->toBeFalse();
});

test('an unpublished tree stays manageable but is not listed for a viewer', function () : void {
	expect(is_tree_allowed(10, 6))->toBeTrue()
		->and(tree_scope_listed(10, 6))->toBeFalse()
		->and(tree_scope_listed(9, 6))->toBeTrue();
});

test('the answer for one user is not reused for another', function () : void {
	expect(is_tree_allowed(9, 6))->toBeTrue()
		->and(is_tree_allowed(9))->toBeFalse()
		->and(is_tree_allowed(9, '6'))->toBeTrue()
		->and($_SESSION['sess_tree_perms'])->toBe([9 => false]);
});

test('a check without a signed-in user is refused and not remembered', function () : void {
	$_SESSION = [];

	expect(is_tree_allowed(9))->toBeFalse()
		->and($_SESSION)->toBe([]);
});

test('the signed-in user\'s answer is remembered however the id is typed', function () : void {
	expect(is_tree_allowed(9))->toBeFalse();

	$queries = $GLOBALS['tree_scope_queries'];

	expect(is_tree_allowed(9, 5))->toBeFalse()
		->and(is_tree_allowed(9, '5'))->toBeFalse()
		->and(is_tree_allowed(9, '0'))->toBeFalse()
		->and($GLOBALS['tree_scope_queries'])->toBe($queries);
});

test('every tree is allowed for a system user and with authentication turned off', function () : void {
	expect(is_tree_allowed(9, -1))->toBeTrue();

	$GLOBALS['tree_scope_auth_method'] = 0;

	expect(is_tree_allowed(9))->toBeTrue()
		->and(is_tree_allowed(9, 5))->toBeTrue();
});
