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
 * #9418: is_tree_allowed() must judge each enabled User Group by its own Tree
 * policy and its own Tree (type 2) exceptions, as get_allowed_trees() does.
 * Both production functions run here against the same SQLite tables.
 */

namespace TreeAllowedGroupPermsTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

if (!defined('SESS_USER_ID')) {
	define('SESS_USER_ID', 'sess_user_id');
}

if (!defined('SESS_TREE_PERMS')) {
	define('SESS_TREE_PERMS', 'sess_tree_perms');
}

function query(string $sql, array $params = []) : array {
	$statement = $GLOBALS['tree_perm_db']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return query($sql, $params);
}

function db_fetch_assoc(string $sql) : array {
	return query($sql);
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return query($sql, $params)[0] ?? [];
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$row = db_fetch_row_prepared($sql, $params);

	return $row === [] ? false : reset($row);
}

function auth_valid_user(int $user_id) : bool {
	return true;
}

function read_config_option(string $name) : mixed {
	return '1';
}

function get_total_row_data(int $user_id, string $sql, array $params, string $class) : int {
	return (int) db_fetch_cell_prepared($sql, $params);
}

foreach (['auth_check_perms', 'auth_tree_permitted', 'is_tree_allowed', 'get_allowed_trees'] as $function) {
	\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

const ALLOW = 1;
const DENY  = 2;
const TREE  = 42;

/**
 * Build user 7, Tree 42 and the given groups.
 *
 * @param array<int, int>                                           $user_perms Types of the user's rows for item 42
 * @param array<int, array{0: int, 1: array<int, int>, 2?: string}> $groups     Policy, row types for item 42, enabled
 */
function scenario(int $user_policy, array $user_perms, array $groups) : void {
	$db = new \PDO('sqlite::memory:');
	$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
	$db->exec('CREATE TABLE graph_tree (id INTEGER, name TEXT, enabled TEXT);
		CREATE TABLE user_auth (id INTEGER, policy_trees INTEGER);
		CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER);
		CREATE TABLE user_auth_group (id INTEGER, policy_trees INTEGER, enabled TEXT);
		CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER);
		CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER);');
	$db->exec("INSERT INTO graph_tree VALUES (42, 'Tree', 'on')");
	$db->exec("INSERT INTO user_auth VALUES (7, $user_policy)");

	foreach ($user_perms as $type) {
		$db->exec("INSERT INTO user_auth_perms VALUES (7, 42, $type)");
	}

	foreach ($groups as $index => $group) {
		$id      = $index + 1;
		$enabled = $group[2] ?? 'on';
		$db->exec("INSERT INTO user_auth_group VALUES ($id, {$group[0]}, '$enabled')");
		$db->exec("INSERT INTO user_auth_group_members VALUES ($id, 7)");

		foreach ($group[1] as $type) {
			$db->exec("INSERT INTO user_auth_group_perms VALUES ($id, 42, $type)");
		}
	}

	$GLOBALS['tree_perm_db'] = $db;
	$_SESSION                = [SESS_USER_ID => 7];
}

beforeEach(function () {
	$this->session = $_SESSION ?? null;
});

afterEach(function () {
	$_SESSION = $this->session;
	unset($GLOBALS['tree_perm_db']);
});

test('is_tree_allowed() follows each group\'s own Tree exceptions (#9418)', function (int $user_policy, array $user_perms, array $groups, bool $allowed) {
	scenario($user_policy, $user_perms, $groups);

	expect(is_tree_allowed(TREE))->toBe($allowed)
		->and($_SESSION[SESS_TREE_PERMS][TREE])->toBe($allowed)
		->and(is_tree_allowed(TREE))->toBe($allowed)
		->and(array_column(get_allowed_trees(), 'id') !== [])->toBe($allowed);
})->with([
	'group exception revokes an allow group'            => [DENY, [], [[ALLOW, [2]]], false],
	'Graph exception with the same id grants nothing'   => [DENY, [], [[DENY, [1]]], false],
	'Device exception with the same id grants nothing'  => [DENY, [], [[DENY, [3]]], false],
	'Graph exception does not revoke an allow group'    => [DENY, [], [[ALLOW, [1]]], true],
	'allow group without an exception'                  => [DENY, [], [[ALLOW, []]], true],
	'deny group with a Tree exception'                  => [DENY, [], [[DENY, [2]]], true],
	'one group\'s exception does not feed another'      => [DENY, [], [[DENY, []], [ALLOW, [2]]], false],
	'one group\'s exception does not revoke another'    => [DENY, [], [[DENY, [2]], [ALLOW, []]], true],
	'user exception does not feed a deny group'         => [ALLOW, [2], [[DENY, []]], false],
	'user exception does not revoke an allow group'     => [ALLOW, [2], [[ALLOW, []]], true],
	'disabled group is ignored'                         => [DENY, [], [[ALLOW, [], '']], false],
	'user without groups'                               => [DENY, [], [], false],
]);

test('is_tree_allowed() agrees with get_allowed_trees() for every two group combination (#9418)', function () {
	$groups = [];

	foreach ([ALLOW, DENY] as $policy) {
		foreach ([[], [1], [2], [3], [1, 2]] as $types) {
			$groups[] = [$policy, $types];
		}
	}

	$different = [];

	foreach ([ALLOW, DENY] as $user_policy) {
		foreach ([[], [2]] as $user_perms) {
			foreach ($groups as $first) {
				foreach ($groups as $second) {
					scenario($user_policy, $user_perms, [$first, $second]);

					if (is_tree_allowed(TREE) !== (get_allowed_trees() !== [])) {
						$different[] = json_encode([$user_policy, $user_perms, $first, $second]);
					}
				}
			}
		}
	}

	expect($different)->toBe([]);
});
