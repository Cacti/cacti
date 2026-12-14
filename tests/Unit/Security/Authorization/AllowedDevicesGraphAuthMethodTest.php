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
 * get_simple_device_perms() lets get_allowed_devices() skip get_policy_where()
 * when a Device policy of Allow has no Device exceptions. Device access alone
 * grants every Device only under Permissive and Device Based graph
 * permissions. Under Restrictive and Graph Template Based permissions the
 * listing must still come from the policy filter, which keeps only Devices
 * with a permitted Graph.
 *
 * The functions are taken from lib/auth.php and loaded into this namespace,
 * whose db_*() functions run their real SQL against an in-memory SQLite
 * database.
 *
 * User 7 allows every Device, denies Graphs by default and is granted Graph
 * Template 5 only. Device 1 has a Graph of Template 5, Device 2 a Graph of
 * Template 6 and Device 3 no Graph. The last test makes user 7 a user who was
 * never restricted: every policy Allow with no exceptions.
 */

namespace AllowedDevicesGraphAuthMethodTest;

require_once dirname(__DIR__, 4) . '/tests/Helpers/SourceSlice.php';

/** Return the in-memory database, created with the fixture rows. */
function db() {
	static $db = null;

	if ($db === null) {
		$db = new \PDO('sqlite::memory:');
		$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		$db->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);

		$db->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER, policy_trees INTEGER)');
		$db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
		$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER, policy_trees INTEGER)');
		$db->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
		$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
		$db->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, disabled TEXT, deleted TEXT, host_template_id INTEGER)');
		$db->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER)');
		$db->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');

		$db->exec('INSERT INTO user_auth VALUES (7, 2, 1, 2, 1)');
		$db->exec('INSERT INTO user_auth_perms VALUES (7, 5, 4)');
		$db->exec("INSERT INTO host VALUES (1, 'alpha', '', '', 0), (2, 'bravo', '', '', 0), (3, 'charlie', '', '', 0)");
		$db->exec("INSERT INTO graph_templates VALUES (5, 'Traffic'), (6, 'CPU')");
		$db->exec('INSERT INTO graph_local VALUES (10, 1, 5), (11, 2, 6)');
	}

	return $db;
}

/** Run a prepared query and return its rows. */
function db_rows($sql, $params = array()) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchAll();
}

function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	$stmt = db()->prepare($sql);
	$stmt->execute($params);

	return $stmt->fetchColumn();
}

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$rows = db_rows($sql, $params);

	return $rows[0] ?? array();
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	return db_rows($sql, $params);
}

function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	return db_rows($sql);
}

function auth_valid_user($user_id) {
	return true;
}

function read_config_option($name, $force = false) {
	return array('auth_method' => '1', 'graph_auth_method' => $GLOBALS['allowed_devices_method'])[$name] ?? '';
}

function read_user_setting($name, $default = false, $force = false, $user = 0) {
	return '';
}

foreach (array('get_fully_simple_perms', 'get_simple_device_perms', 'get_policies', 'get_policy_where', 'get_allowed_devices') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/auth.php', $function, __NAMESPACE__);
}

/**
 * Return the ids of the Devices user 7 may list under a graph permission method.
 *
 * @param int $method The graph_auth_method setting: 1 to 4.
 *
 * @return int[] The permitted Device ids in description order.
 */
function allowed_devices_for_method($method) {
	$GLOBALS['allowed_devices_method'] = (string) $method;

	$total_rows = -1;

	return array_map('intval', array_column(get_allowed_devices('', 'description', '', $total_rows, 7), 'id'));
}

test('Restrictive and Graph Template Based list only Devices with a permitted Graph', function ($method) {
	expect(allowed_devices_for_method($method))->toBe(array(1))
		->and(get_simple_device_perms(7))->toBeFalse();
})->with(array(2, 4));

test('Permissive and Device Based list every Device through the Device shortcut', function ($method) {
	expect(allowed_devices_for_method($method))->toBe(array(1, 2, 3))
		->and(get_simple_device_perms(7))->toBeTrue();
})->with(array(1, 3));

test('Restrictive and Graph Template Based list every Device, including one without a Graph, for a user who was never restricted', function ($method) {
	db()->exec('UPDATE user_auth SET policy_graphs = 1, policy_graph_templates = 1 WHERE id = 7');
	db()->exec('DELETE FROM user_auth_perms');

	try {
		expect(allowed_devices_for_method($method))->toBe(array(1, 2, 3))
			->and(get_simple_device_perms(7))->toBeTrue();
	} finally {
		db()->exec('UPDATE user_auth SET policy_graphs = 2, policy_graph_templates = 2 WHERE id = 7');
		db()->exec('INSERT INTO user_auth_perms VALUES (7, 5, 4)');
	}
})->with(array(2, 4));
