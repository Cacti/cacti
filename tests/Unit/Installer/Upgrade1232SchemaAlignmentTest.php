<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * cacti.sql dropped an index and tightened column definitions after 1.2.31
 * without an upgrade step, so an upgraded database failed
 * cli/audit_database.php where a new one passed.  The 1.2.32 alignment runs
 * unchanged in tests/fixtures/Core/Upgrade1232SchemaAlignmentProbe.php against
 * recorded statements and the column definitions an older database reports.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function upgrade_1232_older_database() : array {
	return array(
		'tables'           => array('data_input_data', 'host', 'host_snmp_cache', 'poller_command', 'poller_item', 'aggregate_graphs', 'poller_output_boost_local_data_ids'),
		'columns'          => array(
			'`host` LIKE'             => array('Field' => 'last_updated', 'Null' => 'YES', 'Extra' => 'on update current_timestamp()'),
			'`host_snmp_cache` LIKE'  => array('Field' => 'last_updated', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
			'`poller_command` LIKE'   => array('Field' => 'last_updated', 'Null' => 'YES', 'Extra' => 'on update current_timestamp()'),
			'`poller_item` LIKE'      => array('Field' => 'last_updated', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
			'`aggregate_graphs` LIKE' => array('Field' => 'created', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
		),
		/* the MEMORY work table of 1.2.30 */
		'boost'            => array(
			'engine'  => 'MEMORY',
			'columns' => array(
				array('COLUMN_NAME' => 'local_data_id', 'COLUMN_TYPE' => 'int(10) unsigned', 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => '0'),
				array('COLUMN_NAME' => 'process_handler', 'COLUMN_TYPE' => 'int(10) unsigned', 'IS_NULLABLE' => 'YES', 'COLUMN_DEFAULT' => '0'),
			),
			'keys'    => array(
				array('INDEX_NAME' => 'PRIMARY', 'key_columns' => 'local_data_id'),
				array('INDEX_NAME' => 'process_handler', 'key_columns' => 'process_handler'),
			),
		),
	);
}

/** The Boost work table as MariaDB reports the cacti.sql definition. */
function upgrade_1232_current_boost() : array {
	$columns = array();

	foreach (array('run_id' => array('char(32)', "''"), 'local_data_id' => array('int(10) unsigned', '0'), 'process_handler' => array('int(10) unsigned', '0'), 'range_handler' => array('bigint(20) unsigned', '0'), 'archive_rows' => array('bigint(20) unsigned', '0')) as $name => $column) {
		$columns[] = array('COLUMN_NAME' => $name, 'COLUMN_TYPE' => $column[0], 'IS_NULLABLE' => 'NO', 'COLUMN_DEFAULT' => $column[1]);
	}

	return array(
		'engine'  => 'InnoDB',
		'columns' => $columns,
		'keys'    => array(
			array('INDEX_NAME' => 'process_handler', 'key_columns' => 'run_id,process_handler,range_handler,local_data_id'),
			array('INDEX_NAME' => 'PRIMARY', 'key_columns' => 'run_id,local_data_id'),
		),
	);
}

function upgrade_1232_statements(string $mode, array $database) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/Upgrade1232SchemaAlignmentProbe.php', array(json_encode(array('mode' => $mode) + $database)))['sql'];
}

test('an older database is brought in line with cacti.sql', function () {
	$sql = upgrade_1232_statements('alignment', upgrade_1232_older_database());

	expect($sql)->toContain('DROP KEY data_input_data.data_input_field_id')
		->and($sql)->toContain('DROP TABLE poller_output_boost_local_data_ids')
		->and($sql)->toContain('RELEASE_LOCK')
		->and($sql)->toContain('UPDATE `host` SET last_updated = CURRENT_TIMESTAMP WHERE last_updated IS NULL')
		->and($sql)->toContain('ALTER TABLE `host` MODIFY COLUMN `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP')
		->and($sql)->toContain('ALTER TABLE `poller_command` MODIFY COLUMN `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP')
		->and($sql)->toContain('ALTER TABLE `aggregate_graphs` MODIFY COLUMN `created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP')
		->and(implode("\n", $sql))->not->toContain('`poller_item`')
		->and(implode("\n", $sql))->not->toContain('`host_snmp_cache`');
});

test('a database that already matches cacti.sql is not altered', function () {
	$database = upgrade_1232_older_database();

	foreach ($database['columns'] as $key => $row) {
		$database['columns'][$key]['Null'] = 'NO';
	}

	$database['columns']['`aggregate_graphs` LIKE']['Extra'] = '';
	$database['tables'] = array_values(array_diff($database['tables'], array('data_input_data')));
	$database['boost']  = upgrade_1232_current_boost();

	expect(upgrade_1232_statements('alignment', $database))->toBe(array());

	/* MySQL 8 reports no integer display widths, and string defaults unquoted */
	foreach ($database['boost']['columns'] as $index => $column) {
		$database['boost']['columns'][$index]['COLUMN_TYPE']    = preg_replace('/int\(\d+\)/', 'int', $column['COLUMN_TYPE']);
		$database['boost']['columns'][$index]['COLUMN_DEFAULT'] = trim($column['COLUMN_DEFAULT'], "'");
	}

	expect(upgrade_1232_statements('alignment', $database))->toBe(array());
});

test('a Boost work table whose run_id has no default is recreated', function () {
	$boost = upgrade_1232_current_boost();

	$boost['columns'][0]['COLUMN_DEFAULT'] = null;

	$sql = upgrade_1232_statements('alignment', array('tables' => array('poller_output_boost_local_data_ids'), 'boost' => $boost));

	expect($sql)->toBe(array('DROP TABLE poller_output_boost_local_data_ids', 'RELEASE_LOCK'));
});

test('a Boost work table an earlier build left partly converted is recreated', function () {
	$boost = upgrade_1232_current_boost();

	array_pop($boost['columns']);

	$sql = upgrade_1232_statements('alignment', array('tables' => array('poller_output_boost_local_data_ids'), 'boost' => $boost));

	expect($sql)->toBe(array('DROP TABLE poller_output_boost_local_data_ids', 'RELEASE_LOCK'));
});

test('the Boost work table is left to the next Boost run while Boost is running', function () {
	$database = array('tables' => array('poller_output_boost_local_data_ids', 'processes'), 'boost' => upgrade_1232_older_database()['boost']);

	$database['boost']['running'] = 1;

	expect(upgrade_1232_statements('alignment', $database))
		->toBe(array('LOG NOTE: Boost is running, its next run recreates poller_output_boost_local_data_ids', 'RELEASE_LOCK'));

	/* a failed process lookup is not taken for an idle Boost */
	$database['boost']['running'] = false;

	expect(upgrade_1232_statements('alignment', $database))
		->toBe(array('LOG NOTE: Boost is running, its next run recreates poller_output_boost_local_data_ids', 'RELEASE_LOCK'));

	/* the database returns the count as a string */
	$database['boost']['running'] = '0';

	expect(upgrade_1232_statements('alignment', $database))
		->toBe(array('DROP TABLE poller_output_boost_local_data_ids', 'RELEASE_LOCK'));

	$database['boost']['running'] = 0;
	$database['boost']['locked']  = 0;

	expect(upgrade_1232_statements('alignment', $database))
		->toBe(array('LOG NOTE: Boost is running, its next run recreates poller_output_boost_local_data_ids'));
});

test('a table an older database does not have is skipped', function () {
	expect(upgrade_1232_statements('alignment', array('tables' => array('host'), 'columns' => array())))->toBe(array());
});

test('the 1.2.32 upgrade runs the alignment before it creates the Boost tables', function () {
	$sql = upgrade_1232_statements('upgrade', upgrade_1232_older_database());

	$alignment = array_search('DROP KEY data_input_data.data_input_field_id', $sql, true);
	$boost     = array_search('upgrade_1_2_32_boost_tables()', $sql, true);

	expect($alignment)->not->toBeFalse()
		->and($boost)->not->toBeFalse()
		->and($alignment)->toBeLessThan($boost)
		->and(array_slice($sql, -2))->toBe(array('upgrade_1_2_32_input_data()', 'upgrade_1_2_32_admin_notifications()'));
});
