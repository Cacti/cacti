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
 * Runs the unchanged user_group_copy() of user_group_admin.php against an
 * in-memory SQLite group table that already holds the "names", copies group 3
 * once for each prefix in "copies", and prints each result and the names of
 * the new groups.
 *
 *   php UserGroupCopyProbe.php '{"names":["Copy 1"],"copies":["Copy","Copy"]}'
 */

namespace CactiUserGroupCopyProbe;

use PDO;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

$GLOBALS['pdo'] = new PDO('sqlite::memory:');
$GLOBALS['pdo']->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$GLOBALS['pdo']->exec("CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, description TEXT NOT NULL DEFAULT '',
	graph_settings TEXT, login_opts INTEGER NOT NULL DEFAULT 1, show_tree TEXT, show_list TEXT, show_preview TEXT NOT NULL DEFAULT 'on',
	policy_graphs INTEGER NOT NULL DEFAULT 1, policy_trees INTEGER NOT NULL DEFAULT 1, policy_hosts INTEGER NOT NULL DEFAULT 1,
	policy_graph_templates INTEGER NOT NULL DEFAULT 1, enabled TEXT NOT NULL DEFAULT 'on')");
$GLOBALS['pdo']->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
$GLOBALS['pdo']->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER)');
$GLOBALS['pdo']->exec("INSERT INTO user_auth_group (id, name) VALUES (3, 'Operators')");

$insert = $GLOBALS['pdo']->prepare('INSERT INTO user_auth_group (name) VALUES (?)');

foreach ($scenario['names'] as $name) {
	$insert->execute(array($name));
}

$first = (int) $GLOBALS['pdo']->query('SELECT MAX(id) FROM user_auth_group')->fetchColumn();

$GLOBALS['affected'] = 0;

function db_qstr($value) {
	return $GLOBALS['pdo']->quote($value);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$statement->execute($params);

	return $statement->fetchColumn();
}

function db_execute_prepared($sql, $params = array()) {
	$statement = $GLOBALS['pdo']->prepare($sql);
	$result    = $statement->execute($params);

	$GLOBALS['affected'] = $statement->rowCount();

	return $result;
}

function db_affected_rows() {
	return $GLOBALS['affected'];
}

function db_fetch_insert_id() {
	return $GLOBALS['pdo']->lastInsertId();
}

function db_begin_transaction() {
	return $GLOBALS['pdo']->beginTransaction();
}

function db_commit_transaction() {
	return $GLOBALS['pdo']->commit();
}

function db_rollback_transaction() {
	return $GLOBALS['pdo']->rollBack();
}

\cacti_fixture_source_function(dirname(__DIR__, 3) . '/user_group_admin.php', 'user_group_copy', __NAMESPACE__);

$results = array();

foreach ($scenario['copies'] as $prefix) {
	$results[] = user_group_copy(3, $prefix);
}

$names = $GLOBALS['pdo']->prepare('SELECT name FROM user_auth_group WHERE id > ? ORDER BY id');
$names->execute(array($first));

print json_encode(array('results' => $results, 'names' => $names->fetchAll(PDO::FETCH_COLUMN)), JSON_THROW_ON_ERROR);
