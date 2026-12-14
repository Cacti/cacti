<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiUpgrade1232InputDataFixture;

use PDO;

/*
 * cacti.sql shipped data_input_data rows for data templates it did not
 * include, and a data template created later with one of those ids inherited
 * SNMP fields of another input method.  upgrade_1_2_32_input_data() runs here
 * unchanged against an in-memory SQLite copy of the three tables, so a wrong
 * join or column fails here rather than during an upgrade.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['input_data_pdo']    = null;
$GLOBALS['input_data_tables'] = array();

function db_table_exists($table) {
	return in_array($table, $GLOBALS['input_data_tables'], true);
}

function db_install_execute($sql, $params = array(), $log = true) {
	$statement = $GLOBALS['input_data_pdo']->prepare($sql);

	return $statement->execute($params) ? 1 : 0;
}

cacti_fixture_source_function(dirname(__DIR__, 3) . '/install/upgrades/1_2_32.php', 'upgrade_1_2_32_input_data', __NAMESPACE__);

beforeEach(function () {
	$pdo = new PDO('sqlite::memory:');
	$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$pdo->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER, data_name TEXT)');
	$pdo->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_input_id INTEGER)');
	$pdo->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER, t_value TEXT, value TEXT, PRIMARY KEY (data_input_field_id, data_template_data_id))');

	// Get SNMP Data (2) owns fields 1 to 3; a script method (5) owns field 20; Stream Data (7) owns field 30
	$pdo->exec("INSERT INTO data_input_fields VALUES (1, 2, 'management_ip'), (2, 2, 'snmp_community'), (3, 2, 'snmp_username'), (20, 5, 'device'), (30, 7, 'provider')");

	$pdo->exec('INSERT INTO data_template_data VALUES
		(4, 0, 7),
		(10, 0, 2),
		(11, 3, 2),
		(12, 4, 5)');

	$pdo->exec("INSERT INTO data_input_data VALUES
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

	$GLOBALS['input_data_pdo']    = $pdo;
	$GLOBALS['input_data_tables'] = array('data_input_data', 'data_input_fields', 'data_template_data');
});

test('orphaned and inherited input data is removed, and every value a data source uses is kept', function () {
	expect(upgrade_1_2_32_input_data())->toBeNull();

	$kept = $GLOBALS['input_data_pdo']->query('SELECT data_template_data_id || ":" || data_input_field_id FROM data_input_data ORDER BY data_template_data_id, data_input_field_id')->fetchAll(PDO::FETCH_COLUMN);

	expect($kept)->toBe(array('4:30', '10:1', '10:2', '11:1', '11:2', '12:20'));
});

test('a database without the input tables is left alone', function () {
	$GLOBALS['input_data_tables'] = array('data_input_data', 'data_input_fields');

	upgrade_1_2_32_input_data();

	expect((int) $GLOBALS['input_data_pdo']->query('SELECT COUNT(*) FROM data_input_data')->fetchColumn())->toBe(11);
});

test('cacti.sql no longer ships input data for data templates it does not include', function () {
	$schema = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');

	expect($schema)->not->toContain('INSERT INTO `data_input_data`')
		->and(file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/1_2_32.php'))->toContain("\tupgrade_1_2_32_input_data();\n");
});
