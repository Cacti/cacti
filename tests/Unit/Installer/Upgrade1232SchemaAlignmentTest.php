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
		'existing_columns' => array(),
		'columns'          => array(
			'`host` LIKE'             => array('Field' => 'last_updated', 'Null' => 'YES', 'Extra' => 'on update current_timestamp()'),
			'`host_snmp_cache` LIKE'  => array('Field' => 'last_updated', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
			'`poller_command` LIKE'   => array('Field' => 'last_updated', 'Null' => 'YES', 'Extra' => 'on update current_timestamp()'),
			'`poller_item` LIKE'      => array('Field' => 'last_updated', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
			'`aggregate_graphs` LIKE' => array('Field' => 'created', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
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
	$database['tables']           = array_values(array_diff($database['tables'], array('data_input_data')));
	$database['existing_columns'] = array('poller_output_boost_local_data_ids.run_id');

	expect(upgrade_1232_statements('alignment', $database))->toBe(array());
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
