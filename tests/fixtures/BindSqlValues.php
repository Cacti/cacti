<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

// Run only against a disposable server with CREATE DATABASE permission. The
// unchanged production functions run real SQL in a unique test database.
if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 2);
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

$GLOBALS['settings'] = ['rrd_autoclean' => '', 'rrd_autoclean_method' => '1', 'boost_rrd_update_enable' => ''];
$GLOBALS['logged'] = [];

function read_config_option($name, $force = false) {
	return $GLOBALS['settings'][$name] ?? '';
}
function cacti_log($message, $output = false, $facility = 'SYSTEM', $level = 0) {
	$GLOBALS['logged'][] = $message;
}
function cacti_debug_backtrace($message = '', $output = false, $log = true, $level = 0, $skip = 0) {
}
function api_plugin_hook_function($name, $data = null) {
	return $data;
}
function poller_push_to_remote_db_connect($device_or_poller, $is_poller = false) {
	return false;
}
function api_data_source_cache_crc_update($poller_id) {
}
function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException($message);
	}
	$GLOBALS['passed']++;
}
function no_sql_errors($label) {
	$errors = array_filter($GLOBALS['logged'], static fn ($line) => stripos($line, 'SQL') !== false);
	check(!cacti_sizeof($errors), $label . ' logged a database error: ' . implode(' | ', $errors));
	$GLOBALS['logged'] = [];
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}
foreach (['get_remote_poller_ids_from_graphs', 'get_remote_poller_ids_from_data_sources', 'get_remote_poller_ids_from_devices'] as $function) {
	cacti_fixture_source_function($root . '/lib/poller.php', $function, '');
}
foreach (['api_data_source_remove_multi', 'api_data_source_disable_multi'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_data_source.php', $function, '');
}
foreach (['getSNMPFields', 'getSNMPValues'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation_tools.php', $function, '');
}
cacti_fixture_source_function($root . '/plugins.php', 'plugin_required_for_others', '');

$database_hostname = getenv('BIND_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('BIND_DB_PORT') ?: '3306';
$database_default  = 'cacti_bind_' . bin2hex(random_bytes(8));
$database_username = getenv('BIND_DB_USER') ?: 'root';
$database_password = getenv('BIND_DB_PASSWORD') ?: '';
$db = new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4", $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database_total_queries = 0;
$config = ['is_web' => false, 'poller_id' => 1];
db_execute_prepared("CREATE DATABASE `$database_default`", [], true, $db);
register_shutdown_function(static function () use ($db, $database_default) {
	db_execute_prepared("DROP DATABASE `$database_default`", [], true, $db);
});
db_execute_prepared("USE `$database_default`", [], true, $db);
$database_sessions = ["$database_hostname:$database_port:$database_default" => $db];
$passed = 0;

// Use checked-in installation DDL instead of maintaining a second schema.
$schema = file_get_contents($root . '/cacti.sql');
$tables = ['data_template_data', 'data_input_data', 'data_template_rrd', 'poller_item', 'data_local', 'data_debug',
	'data_source_stats_daily', 'data_source_stats_hourly', 'data_source_stats_hourly_cache', 'data_source_stats_hourly_last',
	'data_source_stats_monthly', 'data_source_stats_weekly', 'data_source_stats_yearly', 'poller_output', 'poller_output_boost',
	'data_source_purge_action', 'host', 'graph_local', 'host_snmp_cache', 'plugin_config'];
foreach ($tables as $table) {
	check((bool) preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $schema, $match), 'Missing installation table ' . $table);
	$db->exec($match[0]);
}

function seed_data_sources(array $ids) {
	foreach ($ids as $id) {
		db_execute_prepared('INSERT INTO host (id, hostname, description, poller_id) VALUES (?, ?, ?, ?)', [$id, 'h' . $id, 'h' . $id, $id === 3 ? 2 : 1]);
		db_execute_prepared('INSERT INTO data_local (id, host_id) VALUES (?, ?)', [$id, $id]);
		db_execute_prepared("INSERT INTO data_template_data (id, local_data_id, active, data_source_path) VALUES (?, ?, 'on', ?)", [$id * 10, $id, '<path_rra>/ds_' . $id . '.rrd']);
		db_execute_prepared('INSERT INTO data_input_data (data_input_field_id, data_template_data_id, value) VALUES (1, ?, ?)', [$id * 10, 'v' . $id]);
		db_execute_prepared("INSERT INTO data_template_rrd (local_data_id, data_source_name) VALUES (?, 'traffic')", [$id]);
		db_execute_prepared("INSERT INTO poller_item (local_data_id, host_id, rrd_name, rrd_path, arg1) VALUES (?, ?, 'traffic', '', '')", [$id, $id]);
		db_execute_prepared("INSERT INTO poller_output (local_data_id, rrd_name, time, output) VALUES (?, 'traffic', NOW(), '1')", [$id]);
		db_execute_prepared('INSERT INTO data_source_stats_daily (local_data_id, rrd_name, average, peak) VALUES (?, ?, 1, 1)', [$id, 'traffic']);
	}
}

function reset_tables() {
	global $tables;
	foreach ($tables as $table) {
		db_execute_prepared('DELETE FROM `' . $table . '`');
	}
}

// Delete an IN list of data sources and leave an unrelated one untouched.
reset_tables();
seed_data_sources([1, 2, 3, 4]);
$GLOBALS['settings']['rrd_autoclean'] = 'on';
api_data_source_remove_multi([1, 3, 2]);
no_sql_errors('remove_multi');
check(db_fetch_assoc_prepared('SELECT id FROM data_local ORDER BY id') === [['id' => 4]], 'remove_multi left the wrong data_local rows');
check(db_fetch_cell_prepared('SELECT GROUP_CONCAT(data_template_data_id ORDER BY data_template_data_id) FROM data_input_data') === '40', 'remove_multi left the wrong data_input_data rows');
foreach (['data_template_rrd', 'poller_item', 'poller_output', 'data_source_stats_daily'] as $table) {
	check(db_fetch_cell_prepared('SELECT GROUP_CONCAT(local_data_id) FROM `' . $table . '`') === '4', 'remove_multi left the wrong ' . $table . ' rows');
}
check(db_fetch_assoc_prepared('SELECT local_data_id, name, action FROM data_source_purge_action ORDER BY local_data_id') === [
	['local_data_id' => 1, 'name' => 'ds_1.rrd', 'action' => 1],
	['local_data_id' => 2, 'name' => 'ds_2.rrd', 'action' => 1],
	['local_data_id' => 3, 'name' => 'ds_3.rrd', 'action' => 1],
], 'remove_multi queued the wrong autoclean actions');

// An empty list returns before any query.
$before = $database_total_queries;
api_data_source_remove_multi([]);
api_data_source_disable_multi([]);
check($database_total_queries === $before, 'Empty data source lists ran queries');

// Disable across the 1000 id chunk boundary and leave the rest active.
reset_tables();
$ids = range(1, 1003);
foreach (array_chunk($ids, 500) as $chunk) {
	db_execute_prepared("INSERT INTO data_template_data (local_data_id, active) VALUES " . implode(',', array_fill(0, cacti_sizeof($chunk), "(?, 'on')")), $chunk);
	db_execute_prepared("INSERT INTO poller_item (local_data_id, host_id, rrd_name, rrd_path, arg1) VALUES " . implode(',', array_fill(0, cacti_sizeof($chunk), "(?, 1, 'traffic', '', '')")), $chunk);
}
api_data_source_disable_multi(array_combine(range(1, 1002), range(1, 1002)));
no_sql_errors('disable_multi');
check(db_fetch_cell_prepared("SELECT COUNT(*) FROM data_template_data WHERE active = ''") === 1002, 'disable_multi did not disable every listed data source');
check(db_fetch_cell_prepared("SELECT local_data_id FROM data_template_data WHERE active = 'on'") === 1003, 'disable_multi disabled an unlisted data source');
check(db_fetch_cell_prepared('SELECT GROUP_CONCAT(local_data_id) FROM poller_item') === '1003', 'disable_multi left the wrong poller items');

// A list element carrying a quote is compared as a value, not parsed as SQL.
reset_tables();
seed_data_sources([1, 2, 3]);
api_data_source_disable_multi(['1', "3'"]);
no_sql_errors('disable_multi quoted');
check(db_fetch_cell_prepared("SELECT GROUP_CONCAT(local_data_id ORDER BY local_data_id) FROM data_template_data WHERE active = ''") === '1,3', 'disable_multi did not compare a quoted element as a value');

// Remote collector lookups keep their by-reference string contract.
$data_sources = [1, 2, 3];
check(get_remote_poller_ids_from_data_sources($data_sources) === [2 => 2], 'Remote data source lookup returned the wrong collectors');
check($data_sources === '1, 2, 3', 'Remote data source lookup changed its reference contract');
$devices = '3, 1';
check(get_remote_poller_ids_from_devices($devices) === [2 => 2], 'Remote device lookup returned the wrong collectors');
db_execute_prepared('INSERT INTO graph_local (id, host_id) VALUES (7, 3), (8, 1)');
$graphs = [8, 7];
check(get_remote_poller_ids_from_graphs($graphs) === [2 => 2], 'Remote graph lookup returned the wrong collectors');
$empty = '';
check(get_remote_poller_ids_from_devices($empty) === [], 'Empty remote device lookup returned collectors');
no_sql_errors('remote lookups');

// String values containing quotes and placeholders match exactly.
db_execute_prepared("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES
	(5, 1, 'ifAlias', 'plain', '1', ''),
	(5, 1, 'it''s ? alias', 'quoted', '2', ''),
	(5, 2, 'it''s ? alias', 'other query', '3', ''),
	(6, 1, 'it''s ? alias', 'other host', '4', '')");
check(getSNMPValues(5, "it's ? alias", 1) === ['quoted' => 1], 'SNMP values did not match a quoted field name');
check(getSNMPValues(5, "it's ? alias") === ['other query' => 1, 'quoted' => 1], 'SNMP values without a query filter returned the wrong rows');
check(getSNMPFields(5, 1) === ['ifAlias' => 1, "it's ? alias" => 1], 'SNMP fields returned the wrong names');
no_sql_errors('snmp cache');

// plugins.php lists plugins from a copy of plugin_config that carries a requires column.
$db->exec('CREATE TABLE plugin_list LIKE plugin_config');
$db->exec("ALTER TABLE plugin_list ADD COLUMN requires VARCHAR(80) NOT NULL DEFAULT ''");
$db->exec("INSERT INTO plugin_list (directory, name, status, requires) VALUES ('thold', 'Thold', 1, 'monitor'), ('o\\'dir', 'Odd', 4, 'needs_o''dir_plugin'), ('off', 'Off', 0, 'monitor')");
check(plugin_required_for_others(['directory' => 'monitor'], 'plugin_list') === 'Thold', 'Plugin dependency lookup returned the wrong plugins');
check(plugin_required_for_others(['directory' => "o'dir"], 'plugin_list') === "O'dir", 'Plugin dependency lookup did not match a quoted directory');
check(plugin_required_for_others(['directory' => 'absent'], 'plugin_list') === false, 'Plugin dependency lookup matched an absent directory');
no_sql_errors('plugin dependencies');

// Bound values combined with a pre-escaped fragment that contains a placeholder character.
check(db_fetch_assoc_prepared('SELECT field_value FROM host_snmp_cache WHERE host_id = ? AND field_name = ' . db_qstr("it's ? alias") . ' AND snmp_query_id = ?', [5, 1]) === [['field_value' => 'quoted']], 'A quoted fragment shifted the bound placeholders');

print json_encode(['passed' => $passed]);
