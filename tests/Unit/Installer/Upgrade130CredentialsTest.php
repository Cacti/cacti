<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The Credentials plugin gated its pages with the Users/Groups realm.  Once it
 * is part of Cacti, the 1.3.0 upgrade must give the new Manage Credentials
 * realm to every user and group that had Users/Groups, so nobody loses access
 * and nobody gains it.  The grant runs for real against an in-memory database.
 */

namespace Upgrade130CredentialsTest;

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_BASE . '/install/upgrades/1_3_0.php';

function upgrade_credentials_connection_key() : string {
	global $database_default, $database_hostname, $database_port;

	return "$database_hostname:$database_port:$database_default";
}

beforeEach(function () {
	$this->conn = new \FakeMySQLPDO();
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->conn->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER, PRIMARY KEY (realm_id, user_id))');
	$this->conn->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER, PRIMARY KEY (group_id, realm_id))');

	$this->previous = $GLOBALS['database_sessions'] ?? null;

	$GLOBALS['database_sessions'][upgrade_credentials_connection_key()] = $this->conn;
});

afterEach(function () {
	if ($this->previous === null) {
		unset($GLOBALS['database_sessions']);
	} else {
		$GLOBALS['database_sessions'] = $this->previous;
	}
});

test('users and groups with Users/Groups get Manage Credentials, and only they do', function () {
	$this->conn->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (1, 1), (8, 1), (1, 2), (30, 2), (8, 3)');
	$this->conn->exec('INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 1), (2, 8)');

	ob_start();
	upgrade_credentials_realm_1_3_0();
	upgrade_credentials_realm_1_3_0();
	ob_end_clean();

	$users  = $this->conn->query('SELECT user_id FROM user_auth_realm WHERE realm_id = 30 ORDER BY user_id')->fetchAll(\PDO::FETCH_COLUMN);
	$groups = $this->conn->query('SELECT group_id FROM user_auth_group_realm WHERE realm_id = 30 ORDER BY group_id')->fetchAll(\PDO::FETCH_COLUMN);

	expect(array_map('intval', $users))->toBe([1, 2])
		->and(array_map('intval', $groups))->toBe([1]);
});

test('running the upgrade again does not give the realm back after it was removed', function () {
	$this->conn->exec('INSERT INTO user_auth_realm (realm_id, user_id) VALUES (1, 1), (1, 2)');
	$this->conn->exec('INSERT INTO user_auth_group_realm (group_id, realm_id) VALUES (1, 1)');

	ob_start();
	upgrade_credentials_realm_1_3_0();
	ob_end_clean();

	$this->conn->exec('DELETE FROM user_auth_realm WHERE realm_id = 30 AND user_id = 2');
	$this->conn->exec('DELETE FROM user_auth_group_realm WHERE realm_id = 30');

	ob_start();
	upgrade_credentials_realm_1_3_0();
	ob_end_clean();

	$users  = $this->conn->query('SELECT user_id FROM user_auth_realm WHERE realm_id = 30')->fetchAll(\PDO::FETCH_COLUMN);
	$groups = $this->conn->query('SELECT group_id FROM user_auth_group_realm WHERE realm_id = 30')->fetchAll(\PDO::FETCH_COLUMN);

	expect(array_map('intval', $users))->toBe([1])
		->and($groups)->toBe([]);
});

test('the upgrade forgets the plugin registration but keeps every other plugin', function () {
	$this->conn->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT, status INTEGER)');
	$this->conn->exec('CREATE TABLE plugin_hooks (id INTEGER PRIMARY KEY, name TEXT, hook TEXT)');
	$this->conn->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT)');
	$this->conn->exec('CREATE TABLE plugin_db_changes (id INTEGER PRIMARY KEY, plugin TEXT, `table` TEXT)');

	$this->conn->exec("INSERT INTO plugin_config (directory, status) VALUES ('credentials', 1), ('thold', 1)");
	$this->conn->exec("INSERT INTO plugin_hooks (name, hook) VALUES ('credentials', 'config_arrays'), ('thold', 'config_arrays')");
	$this->conn->exec("INSERT INTO plugin_realms (plugin, file) VALUES ('thold', 'thold.php')");
	$this->conn->exec("INSERT INTO plugin_db_changes (plugin, `table`) VALUES ('credentials', 'credentials'), ('credentials', 'credential_providers'), ('thold', 'thold_data')");

	ob_start();
	upgrade_credentials_plugin_rows_1_3_0();
	ob_end_clean();

	foreach (['plugin_config' => 'directory', 'plugin_hooks' => 'name', 'plugin_realms' => 'plugin', 'plugin_db_changes' => 'plugin'] as $table => $column) {
		expect($this->conn->query("SELECT DISTINCT $column FROM $table")->fetchAll(\PDO::FETCH_COLUMN))->toBe(['thold']);
	}
});

test('the 1.3.0 upgrade adopts the credentials tables', function () {
	$source = file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php');

	$start = strpos($source, 'function upgrade_to_1_3_0()');
	$end   = strpos($source, "\n}\n", $start);
	$body  = substr($source, $start, $end - $start);

	expect($body)->toContain("\tupgrade_credentials_1_3_0();\n");
});
