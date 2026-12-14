<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiUpgrade1232SchemaAlignmentFixture;

/*
 * cacti.sql dropped an index and tightened column definitions after 1.2.31
 * without an upgrade step, so an upgraded database failed
 * cli/audit_database.php where a new one passed.  The 1.2.32 alignment runs
 * here unchanged against recorded statements and the column definitions an
 * older database reports.
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$GLOBALS['alignment_tables']  = array();
$GLOBALS['alignment_columns'] = array();
$GLOBALS['alignment_sql']     = array();

function db_table_exists($table) {
	return in_array($table, $GLOBALS['alignment_tables'], true);
}

function db_fetch_row($sql) {
	foreach ($GLOBALS['alignment_columns'] as $key => $row) {
		if (strpos($sql, $key) !== false) {
			return $row;
		}
	}

	return array();
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function db_install_drop_key($table, $type, $key) {
	$GLOBALS['alignment_sql'][] = "DROP $type $table.$key";

	return 3;
}

function db_column_exists($table, $column) {
	return in_array("$table.$column", $GLOBALS['alignment_existing_columns'], true);
}

function db_install_drop_table($table) {
	$GLOBALS['alignment_sql'][] = "DROP TABLE $table";

	return 3;
}

function db_install_execute($sql, $params = array(), $log = true) {
	$GLOBALS['alignment_sql'][] = preg_replace('/\s+/', ' ', $sql);

	return 3;
}

cacti_fixture_source_function(dirname(__DIR__, 3) . '/install/upgrades/1_2_32.php', 'upgrade_1_2_32_schema_alignment', __NAMESPACE__);

beforeEach(function () {
	$GLOBALS['alignment_tables']  = array('data_input_data', 'host', 'host_snmp_cache', 'poller_command', 'poller_item', 'aggregate_graphs', 'poller_output_boost_local_data_ids');
	$GLOBALS['alignment_existing_columns'] = array();
	$GLOBALS['alignment_sql']     = array();
	$GLOBALS['alignment_columns'] = array(
		'`host` LIKE'            => array('Field' => 'last_updated', 'Null' => 'YES', 'Extra' => 'on update current_timestamp()'),
		'`host_snmp_cache` LIKE' => array('Field' => 'last_updated', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
		'`poller_command` LIKE'  => array('Field' => 'last_updated', 'Null' => 'YES', 'Extra' => 'on update current_timestamp()'),
		'`poller_item` LIKE'     => array('Field' => 'last_updated', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
		'`aggregate_graphs` LIKE' => array('Field' => 'created', 'Null' => 'NO', 'Extra' => 'on update current_timestamp()'),
	);
});

test('an older database is brought in line with cacti.sql', function () {
	upgrade_1_2_32_schema_alignment();

	$sql = $GLOBALS['alignment_sql'];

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
	foreach ($GLOBALS['alignment_columns'] as $key => $row) {
		$GLOBALS['alignment_columns'][$key]['Null'] = 'NO';
	}

	$GLOBALS['alignment_columns']['`aggregate_graphs` LIKE']['Extra'] = '';
	$GLOBALS['alignment_tables'] = array_diff($GLOBALS['alignment_tables'], array('data_input_data'));
	$GLOBALS['alignment_existing_columns'] = array('poller_output_boost_local_data_ids.run_id');

	upgrade_1_2_32_schema_alignment();

	expect($GLOBALS['alignment_sql'])->toBe(array());
});

test('the 1.2.32 upgrade runs the alignment before it creates the Boost tables', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/1_2_32.php');

	expect($source)->toContain("\tupgrade_1_2_32_schema_alignment();\n\n\tupgrade_1_2_32_boost_tables();\n");
});
