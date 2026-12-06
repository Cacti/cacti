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
 * cacti.sql shipped data_input_data rows for data templates it did not
 * include, and a data template created later with one of those ids inherited
 * SNMP fields of another input method.  The 1.3.0 cleanup runs for real
 * against an in-memory database, so a wrong join or column fails here rather
 * than during an upgrade.
 */

namespace Upgrade130InputDataTest;

// Upgrades run as the installer, which keeps db_table_exists() from caching tables a test drops
if (!defined('IN_CACTI_INSTALL')) {
	define('IN_CACTI_INSTALL', true);
}

require_once dirname(__DIR__, 2) . '/Helpers/CactiStubs.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_BASE . '/install/upgrades/1_3_0.php';

/**
 * Returns the connection key db_execute_prepared() looks up by default.
 *
 * @return string
 */
function upgrade_input_data_connection_key() : string {
	global $database_default, $database_hostname, $database_port;

	return "$database_hostname:$database_port:$database_default";
}

beforeEach(function () {
	$this->conn = new \FakeMySQLPDO();
	// db_install_execute() reads its log settings
	$this->conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->conn->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, data_name TEXT)');
	$this->conn->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_input_id INTEGER)');
	$this->conn->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_input_field_id, data_template_data_id))');

	// Get SNMP Data (2) owns fields 1 to 3; a script method (5) owns field 20; Stream Data (7) owns field 30
	$this->conn->exec("INSERT INTO data_input_fields VALUES (1, 2, 'management_ip'), (2, 2, 'snmp_community'), (3, 2, 'snmp_username'), (20, 5, 'device'), (30, 7, 'provider')");
	$this->conn->exec('INSERT INTO data_template_data VALUES (4, 0, 7), (10, 0, 2), (11, 3, 2), (12, 4, 5)');
	$this->conn->exec("INSERT INTO data_input_data VALUES
		(1, 68, '', ''),
		(2, 68, '', ''),
		(1, 4, '', ''),
		(2, 4, '', ''),
		(30, 4, 'on', 'telegraf'),
		(1, 10, 'on', ''),
		(2, 10, 'on', ''),
		(1, 11, '', '10.0.0.1'),
		(2, 11, '', 'public'),
		(20, 12, '', 'eth0'),
		(20, 99, '', 'gone')");

	$this->previous = $GLOBALS['database_sessions'] ?? null;

	$GLOBALS['database_sessions'][upgrade_input_data_connection_key()] = $this->conn;
});

afterEach(function () {
	if ($this->previous === null) {
		unset($GLOBALS['database_sessions']);
	} else {
		$GLOBALS['database_sessions'] = $this->previous;
	}
});

test('orphaned and inherited input data is removed, and every value a data source uses is kept', function () {
	ob_start();
	upgrade_input_data_1_3_0();
	ob_end_clean();

	$kept = $this->conn->query('SELECT data_template_data_id || ":" || data_input_field_id FROM data_input_data ORDER BY data_template_data_id, data_input_field_id')->fetchAll(\PDO::FETCH_COLUMN);

	expect($kept)->toBe(['4:30', '10:1', '10:2', '11:1', '11:2', '12:20']);
});

test('a database without the input tables is left alone', function () {
	$this->conn->exec('DROP TABLE data_template_data');

	ob_start();
	upgrade_input_data_1_3_0();
	ob_end_clean();

	expect((int) $this->conn->query('SELECT COUNT(*) FROM data_input_data')->fetchColumn())->toBe(11);
});

test('cacti.sql no longer ships input data for data templates it does not include', function () {
	expect(file_get_contents(CACTI_PATH_BASE . '/cacti.sql'))->not->toContain('INSERT INTO `data_input_data`')
		->and(file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php'))->toContain("\tupgrade_input_data_1_3_0();\n");
});
