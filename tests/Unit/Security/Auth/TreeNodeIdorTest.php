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
 * api_tree_create_node(), api_tree_delete_node() and api_tree_rename_node()
 * validated only that tree_id was a positive number, so any authenticated user
 * could create, delete, or rename nodes in another user's tree (IDOR). Each now
 * rejects an out-of-range tree_id and then checks is_tree_allowed($tree_id),
 * bailing out before any write when the caller may not touch the tree.
 */

require_once dirname(__DIR__, 3) . '/Helpers/FakeMySQLPDO.php';
require_once dirname(__DIR__, 4) . '/lib/api_tree.php';

/*
 * Each writer runs against a database holding one node in tree 5. User 9 is
 * signed in with the policy that denies every tree and has no Tree permission,
 * so is_tree_allowed() looks the tree up, refuses it, and caches the refusal
 * in $_SESSION[SESS_TREE_PERMS]. A writer that went past either guard would
 * add, delete or rename the node.
 */
beforeEach(function () : void {
	global $database_sessions, $database_hostname, $database_port, $database_default;

	$this->db = new FakeMySQLPDO();

	// the tree write lock is a MySQL named lock; grant it, so a writer that got
	// past the guards would reach its write instead of stopping at the lock
	foreach (['GET_LOCK' => fn () => 1, 'RELEASE_LOCK' => fn () => 1, 'SHA1' => 'sha1', 'DATABASE' => fn () => 'cacti', 'CONCAT' => fn (...$parts) => implode('', $parts)] as $name => $callback) {
		$this->db->sqliteCreateFunction($name, $callback);
	}
	$this->db->exec('CREATE TABLE graph_tree (id INTEGER PRIMARY KEY, name TEXT, user_id INTEGER, locked INTEGER, sequence INTEGER)');
	$this->db->exec('CREATE TABLE graph_tree_items (id INTEGER PRIMARY KEY, parent INTEGER, position INTEGER, graph_tree_id INTEGER, local_graph_id INTEGER, title TEXT, host_id INTEGER, site_id INTEGER, host_grouping_type INTEGER, sort_children_type INTEGER, graph_regex TEXT, host_regex TEXT)');
	$this->db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, policy_trees INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, type INTEGER, item_id INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, policy_trees INTEGER, enabled TEXT)');
	$this->db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$this->db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, type INTEGER, item_id INTEGER)');
	$this->db->exec('INSERT INTO user_auth (id, policy_trees) VALUES (9, 2)');
	$this->db->exec("INSERT INTO graph_tree (id, name, user_id, locked, sequence) VALUES (5, 'other user', 2, 0, 1)");
	$this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, local_graph_id, title, host_id, site_id) VALUES (7, 0, 1, 5, 0, 'keep', 0, 0)");

	// CactiTestCase restores the connection and the session this replaces
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->db;

	$_SESSION[SESS_USER_ID] = 9;
	unset($_SESSION[SESS_TREE_PERMS]);
});

/** Run one writer on a tree and return the tree's items afterwards. */
function tree_idor_call(FakeMySQLPDO $db, string $fn, int $tree_id) : array {
	ob_start();

	try {
		match ($fn) {
			'api_tree_create_node' => api_tree_create_node($tree_id, '0', 0, 'added'),
			'api_tree_delete_node' => api_tree_delete_node($tree_id, 'tbranch:7'),
			'api_tree_rename_node' => api_tree_rename_node($tree_id, 'tbranch:7', 'renamed'),
		};
	} finally {
		ob_end_clean();
	}

	return $db->query('SELECT id, title FROM graph_tree_items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}

dataset('tree writers', ['api_tree_create_node', 'api_tree_delete_node', 'api_tree_rename_node']);

test('the tree writer refuses trees the user may not access', function (string $fn) {
	expect(tree_idor_call($this->db, $fn, 5))->toBe([['id' => 7, 'title' => 'keep']]);

	// the refusal came from the permission check, which ran for this tree
	expect($_SESSION[SESS_TREE_PERMS] ?? [])->toBe([5 => false]);
})->with('tree writers');

test('the tree writer refuses every tree when no user is signed in', function (string $fn) {
	unset($_SESSION[SESS_USER_ID]);

	expect(tree_idor_call($this->db, $fn, 5))->toBe([['id' => 7, 'title' => 'keep']]);
})->with('tree writers');

test('the tree writer rejects an out-of-range tree_id before the permission lookup', function (string $fn) {
	foreach ([0, -1] as $tree_id) {
		expect(tree_idor_call($this->db, $fn, $tree_id))->toBe([['id' => 7, 'title' => 'keep']], (string) $tree_id);
	}

	// is_tree_allowed() caches into $_SESSION and hits the database, so a
	// 0/negative id must fail as bad input first and leave no cached verdict
	expect($_SESSION[SESS_TREE_PERMS] ?? [])->toBe([]);
})->with('tree writers');
