<?php
declare(strict_types=1);
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the data query functions that duplicate a data query, read its XML file
 * and choose its sort field, in their own process so that request coverage can
 * attribute the executed lines to lib/data_query.php.
 */

namespace Cacti\Test\DataQueryChangedLines;

use RuntimeException;

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require dirname(__DIR__, 2) . '/bootstrap-unit.php';

$root = dirname(__DIR__, 3);

$GLOBALS['config']['library_path'] = $root . '/lib';
$GLOBALS['config']['base_path']    = sys_get_temp_dir() . '/cacti-dq-lines-' . bin2hex(random_bytes(6));

$saved = array();
$fail  = array();
$tx    = array();
$rows  = array();
$trace = false;
$begin = true;
$commit = true;
$cache = array();
$xml   = array();

function check($condition, $message) {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $message);
	}
}

function cacti_log(...$arguments) {
}
function read_config_option($name, $force = false) {
	global $trace;

	return ($name === 'data_source_trace' && $trace) ? 'on' : '';
}
function query_debug_timer_offset($section, $message) {
}
function __esc(...$args) {
	return vsprintf(array_shift($args), $args);
}
function db_begin_transaction() {
	global $tx, $begin;
	$tx[] = 'begin';

	return $begin;
}
function db_commit_transaction() {
	global $tx, $commit;
	$tx[] = 'commit';

	return $commit;
}
function db_rollback_transaction() {
	global $tx;
	$tx[] = 'rollback';

	return true;
}
function sql_save($array, $table) {
	global $saved, $fail;
	$saved[] = $table;

	return in_array($table, $fail, true) ? false : 100 + count($saved);
}
function db_execute_prepared($sql, $parameters = array()) {
	global $saved, $fail;
	$saved[] = 'snmp_query_graph_rrd';

	return !in_array('snmp_query_graph_rrd', $fail, true);
}
function db_fetch_row_prepared($sql, $parameters = array()) {
	global $rows;

	return $rows['snmp_query'][$parameters[0]] ?? array();
}
function db_fetch_assoc_prepared($sql, $parameters = array()) {
	global $rows, $cache;

	foreach (array('snmp_query_graph_rrd_sv', 'snmp_query_graph_rrd', 'snmp_query_graph_sv', 'snmp_query_graph') as $table) {
		if (str_contains($sql, 'FROM ' . $table . "\n")) {
			return $rows[$table][$parameters[0]] ?? array();
		}
	}

	return array_map(static fn ($value) => array('field_value' => $value), $cache[$parameters[2]] ?? array());
}
function db_fetch_cell_prepared($sql, $parameters = array()) {
	global $cache;

	if (str_contains($sql, 'xml_path')) {
		return '<path_cacti>/resource/script_queries/unreadable.xml';
	}
	if (str_contains($sql, 'COUNT(DISTINCT snmp_index)')) {
		return count(reset($cache));
	}
	if (str_contains($sql, 'COUNT(DISTINCT field_value)')) {
		return count(array_unique($cache[$parameters[2]]));
	}

	return count(array_filter(array_count_values($cache[$parameters[2]]), static fn ($c) => $c > 1));
}
function get_data_query_array($id) {
	global $xml;

	return $xml;
}

foreach (array('data_query_duplicate', 'get_ordered_index_type_list') as $name) {
	\cacti_fixture_source_function($root . '/lib/data_query.php', $name, __NAMESPACE__);
}

/* duplicate: complete, then a failure at every level */
$rows = array(
	'snmp_query'              => array(7 => array('id' => 7, 'name' => 'Interfaces', 'hash' => 'old')),
	'snmp_query_graph'        => array(7 => array(array('id' => 3, 'snmp_query_id' => 7))),
	'snmp_query_graph_rrd'    => array(3 => array(array('snmp_query_graph_id' => 3, 'data_template_id' => 5, 'data_template_rrd_id' => 9, 'snmp_field_name' => 'in'))),
	'snmp_query_graph_rrd_sv' => array(3 => array(array('id' => 1, 'snmp_query_graph_id' => 3))),
	'snmp_query_graph_sv'     => array(3 => array(array('id' => 2, 'snmp_query_graph_id' => 3))),
);

check(data_query_duplicate(7, 'Copy of <dataquery_name>') === 101, 'a complete duplicate returns the new id');
check($tx === array('begin', 'commit'), 'a complete duplicate is committed');
check(data_query_duplicate(99, 'Copy') === false, 'an unknown data query is refused');

foreach (array('snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv') as $table) {
	$tx   = array();
	$fail = array($table);
	check(data_query_duplicate(7, 'Copy') === false, "a failed save of $table is reported");
	check($tx === array('begin', 'rollback'), "a failed save of $table is rolled back");
}

/* a caller that has a transaction open keeps it, and a begin or commit that fails is reported */
$GLOBALS['database_hostname'] = 'localhost';
$GLOBALS['database_port']     = '3306';
$GLOBALS['database_default']  = 'cacti';
$GLOBALS['database_sessions'] = array('localhost:3306:cacti' => new class {
	public function inTransaction() {
		return true;
	}
});
$tx   = array();
$fail = array('snmp_query_graph');
check(data_query_duplicate(7, 'Copy') === false, 'a failed save inside the transaction of a caller is reported');
$fail = array();
check(data_query_duplicate(7, 'Copy') !== false && $tx === array(), 'a caller keeps its transaction');
unset($GLOBALS['database_sessions']);

$begin = false;
$tx    = array();
check(data_query_duplicate(7, 'Copy') === false && $tx === array('begin'), 'a transaction that cannot start is reported');
$begin = true;

$commit = false;
check(data_query_duplicate(7, 'Copy') === false, 'a commit that fails is reported');
$commit = true;

$rows['snmp_query'] = array(8 => array('id' => 8, 'name' => 'Plain', 'hash' => 'old'));
$rows['snmp_query_graph'] = array();
check(data_query_duplicate(8, 'Copy') !== false, 'a data query without graph templates is duplicated');

/* sort fields of a data query that has an index_order_type but no index_order, traced */
$trace = true;
$cache = array('batteryIndex' => array('1.1', '1.2'));
$xml   = array('oid_index' => '.1.2.3', 'index_order_type' => 'alphabetic', 'fields' => array(
	'batteryIndex' => array('direction' => 'input', 'source' => 'value', 'oid' => '.1.2.3'),
));
set_error_handler(static function ($level, $message) {
	throw new RuntimeException($message);
});
check(get_ordered_index_type_list(1, 1) === array('batteryIndex'), 'a traced data query without index_order lists its index field');
restore_error_handler();

echo "Data query changed lines passed\n";
