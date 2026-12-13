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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

// Loaded by InstallerChangedCoverage.php: runs the installer schema helpers,
// and the 1.2.20 migration that uses them, over stand-ins for the database
// layer, and checks the columns they record.

namespace CactiInstallerRecordingFixture;

use RuntimeException;

$GLOBALS['cacti_recording'] = ['columns' => ['reports_items.host_id'], 'executed' => []];

function db_table_exists($table, ...$args) {
	return true;
}
function db_column_exists($table, $column, ...$args) {
	return in_array($table . '.' . $column, $GLOBALS['cacti_recording']['columns'], true);
}
function db_add_column(...$args) {
	return true;
}
function db_change_column(...$args) {
	return true;
}
function db_update_table(...$args) {
	return true;
}
function db_execute($sql, ...$args) {
	$GLOBALS['cacti_recording']['executed'][] = $sql;

	return true;
}
function db_execute_prepared($sql, ...$args) {
	return db_execute($sql);
}
function db_install_add_cache(...$args) {
}
function db_fetch_assoc(...$args) {
	return [];
}
function db_fetch_assoc_prepared(...$args) {
	return [];
}
function db_fetch_row_prepared(...$args) {
	return [];
}
function db_fetch_cell_prepared(...$args) {
	return '';
}
function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

foreach (['install_record_columns', 'install_record_sql', 'install_recorded_columns', 'install_reset_recorded_columns',
	'db_install_execute', 'db_install_add_column', 'db_install_change_column', 'db_install_update_table', 'db_install_record_execute'] as $helper) {
	cacti_fixture_source_function($root . '/install/functions.php', $helper, __NAMESPACE__);
}
cacti_fixture_source_function($root . '/install/upgrades/1_2_20.php', 'upgrade_to_1_2_20', __NAMESPACE__);

install_reset_recorded_columns();
db_install_add_column('host', ['name' => 'graphs', 'type' => 'int']);
db_install_add_column('host', ['name' => 'graphs', 'type' => 'int']);
db_install_change_column('host', ['old_name' => 'legacy_name', 'name' => 'renamed', 'type' => 'int']);
db_install_update_table('sites', ['columns' => [['name' => 'region'], ['name' => 'disabled']]]);
db_install_execute("ALTER TABLE data_source_stats_daily ADD COLUMN p95n DOUBLE, DROP PRIMARY KEY, ADD PRIMARY KEY(local_data_id, rrd_name, cf)");
db_install_execute("UPDATE settings SET value = ''");
upgrade_to_1_2_20();

$expected = ['host.graphs', 'host.renamed', 'sites.region', 'sites.disabled', 'data_source_stats_daily.p95n', 'reports_items.site_id'];

if (install_recorded_columns() !== $expected) {
	throw new RuntimeException('The installer helpers did not record the columns they were asked to add: ' . implode(', ', install_recorded_columns()));
}

if (!in_array("ALTER TABLE reports_items\n\t\t\tADD COLUMN site_id int default \"-1\" AFTER graph_name_regexp", $GLOBALS['cacti_recording']['executed'], true)) {
	throw new RuntimeException('db_install_record_execute() did not run the statement');
}
install_reset_recorded_columns();

if (install_recorded_columns() !== []) {
	throw new RuntimeException('install_reset_recorded_columns() kept columns from an earlier run');
}
