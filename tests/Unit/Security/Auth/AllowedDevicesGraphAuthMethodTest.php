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
 * get_simple_device_perms() lets get_allowed_devices() skip get_policy_where()
 * when a Device policy of Allow has no Device exceptions. Device access alone
 * grants every Device only under Permissive and Device Based graph
 * permissions. Under Restrictive and Graph Template Based permissions the
 * listing must still come from the policy filter, which keeps only Devices
 * with a permitted Graph.
 *
 * User 7 allows every Device, denies Graphs by default and is granted Graph
 * Template 5 only. Device 1 has a Graph of Template 5, Device 2 a Graph of
 * Template 6 and Device 3 no Graph. The last test makes user 7 a user who was
 * never restricted: every policy Allow with no exceptions.
 */

beforeEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$this->previous_config  = $config;
	$this->previous_session = $_SESSION ?? null;

	// user 7 is the session user, so the settings read comes from this copy and not from the database
	$_SESSION[SESS_USER_ID] = 7;
	$_SESSION[OPTIONS_USER] = ['hide_disabled' => ''];

	$this->conn = new FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$config[OPTIONS_CLI]['auth_method'] = AUTH_METHOD_CACTI;
	$this->conn->exec('CREATE TABLE user_auth (id INTEGER PRIMARY KEY, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER, policy_trees INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER, policy_trees INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER)');
	$this->conn->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$this->conn->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, disabled TEXT, deleted TEXT, host_template_id INTEGER, site_id INTEGER)');
	$this->conn->exec('CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)');
	$this->conn->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, host_id INTEGER, graph_template_id INTEGER)');
	$this->conn->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');

	$this->conn->exec('INSERT INTO user_auth VALUES (7, 2, 1, 2, 1)');
	$this->conn->exec('INSERT INTO user_auth_perms VALUES (7, 5, 4)');
	$this->conn->exec("INSERT INTO host VALUES (1, 'alpha', '', '', 0, 0), (2, 'bravo', '', '', 0, 0), (3, 'charlie', '', '', 0, 0)");
	$this->conn->exec("INSERT INTO graph_templates VALUES (5, 'Traffic'), (6, 'CPU')");
	$this->conn->exec('INSERT INTO graph_local VALUES (10, 1, 5), (11, 2, 6)');

	$this->previous_db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;

	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->conn;
});

afterEach(function () {
	global $config, $database_sessions, $database_hostname, $database_port, $database_default;

	$config = $this->previous_config;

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
 * Return the ids of the Devices user 7 may list under a graph permission method.
 *
 * @param int $method The graph_auth_method setting: 1 to 4.
 *
 * @return int[] The permitted Device ids in description order.
 */
function allowed_devices_for_method(int $method) : array {
	global $config;

	$config[OPTIONS_CLI]['graph_auth_method'] = (string) $method;

	$total_rows = -1;

	return array_map(intval(...), array_column(get_allowed_devices('', 'description', '', $total_rows, 7), 'id'));
}

test('Restrictive and Graph Template Based list only Devices with a permitted Graph', function (int $method) {
	expect(allowed_devices_for_method($method))->toBe([1])
		->and(get_simple_device_perms(7))->toBeFalse();
})->with([2, 4]);

test('Permissive and Device Based list every Device through the Device shortcut', function (int $method) {
	expect(allowed_devices_for_method($method))->toBe([1, 2, 3])
		->and(get_simple_device_perms(7))->toBeTrue();
})->with([1, 3]);

test('Restrictive and Graph Template Based list every Device, including one without a Graph, for a user who was never restricted', function (int $method) {
	$this->conn->exec('UPDATE user_auth SET policy_graphs = 1, policy_graph_templates = 1 WHERE id = 7');
	$this->conn->exec('DELETE FROM user_auth_perms');

	expect(allowed_devices_for_method($method))->toBe([1, 2, 3])
		->and(get_simple_device_perms(7))->toBeTrue();
})->with([2, 4]);
