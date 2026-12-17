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
 * Runs the unchanged 1.2.32 upgrade of install/upgrades/1_2_32.php against
 * the tables and column definitions an older database reports, and prints the
 * statements it sends. Mode "alignment" runs upgrade_1_2_32_schema_alignment(),
 * mode "upgrade" runs upgrade_to_1_2_32() with its other steps recorded.
 *
 *   php Upgrade1232SchemaAlignmentProbe.php '{"mode":"alignment","tables":[...],"columns":{...},"boost":{...}}'
 */

namespace Upgrade1232SchemaAlignmentProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$sql      = array();

function db_table_exists($table) {
	return in_array($table, $GLOBALS['scenario']['tables'] ?? array(), true);
}

function db_fetch_row($sql) {
	foreach ($GLOBALS['scenario']['columns'] ?? array() as $key => $row) {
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
	$GLOBALS['sql'][] = "DROP $type $table.$key";

	return 3;
}

/* the Boost work table as information_schema reports it, and whether Boost is running */
function db_fetch_cell_prepared($sql, $params = array()) {
	return $GLOBALS['scenario']['boost']['engine'] ?? 'MEMORY';
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$boost = $GLOBALS['scenario']['boost'] ?? array();

	return strpos($sql, 'information_schema.STATISTICS') !== false ? ($boost['keys'] ?? array()) : ($boost['columns'] ?? array());
}

function db_fetch_cell($sql) {
	$boost = $GLOBALS['scenario']['boost'] ?? array();

	if (strpos($sql, 'GET_LOCK') !== false) {
		return $boost['locked'] ?? 1;
	}

	if (strpos($sql, 'RELEASE_LOCK') !== false) {
		$GLOBALS['sql'][] = 'RELEASE_LOCK';

		return 1;
	}

	return $boost['running'] ?? 0;
}

function cacti_log($message) {
	$GLOBALS['sql'][] = "LOG $message";
}

function db_install_drop_table($table) {
	$GLOBALS['sql'][] = "DROP TABLE $table";

	return 3;
}

function db_install_execute($sql, $params = array(), $log = true) {
	$GLOBALS['sql'][] = preg_replace('/\s+/', ' ', $sql);

	return 3;
}

function db_install_add_column($table, $column) {
	$GLOBALS['sql'][] = "ADD COLUMN $table." . $column['name'];
}

function db_install_add_key($table, $type, $key, $columns) {
	$GLOBALS['sql'][] = "ADD $type $table.$key";
}

function upgrade_1_2_32_boost_tables() {
	$GLOBALS['sql'][] = 'upgrade_1_2_32_boost_tables()';
}

function upgrade_1_2_32_input_data() {
	$GLOBALS['sql'][] = 'upgrade_1_2_32_input_data()';
}

function upgrade_1_2_32_admin_notifications() {
	$GLOBALS['sql'][] = 'upgrade_1_2_32_admin_notifications()';
}

$file = dirname(__DIR__, 3) . '/install/upgrades/1_2_32.php';

\cacti_fixture_source_function($file, 'upgrade_1_2_32_schema_alignment', __NAMESPACE__);
\cacti_fixture_source_function($file, 'upgrade_1_2_32_boost_work_table', __NAMESPACE__);
\cacti_fixture_source_function($file, 'upgrade_1_2_32_boost_work_table_current', __NAMESPACE__);
\cacti_fixture_source_function($file, 'upgrade_1_2_32_column_default', __NAMESPACE__);

if ($scenario['mode'] == 'upgrade') {
	\cacti_fixture_source_function($file, 'upgrade_to_1_2_32', __NAMESPACE__);

	upgrade_to_1_2_32();
} else {
	upgrade_1_2_32_schema_alignment();
}

print json_encode(array('sql' => $sql));
