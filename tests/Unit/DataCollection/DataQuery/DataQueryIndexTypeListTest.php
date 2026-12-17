<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Characterizes the sort fields get_ordered_index_type_list() offers for the
 * shipped data queries. index_order_type names the display order of the
 * fields; it has never limited which field may be the sort field, so
 * interface.xml (type numeric) keeps ifName, a text field, first. Making it a
 * filter would move existing devices to another sort field on upgrade.
 */

namespace Cacti\Test\DataQueryIndexTypeList;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/lib/xml.php';

$root = dirname(__DIR__, 4);

foreach (array('get_ordered_index_type_list', 'calculate_or_set_index_order') as $name) {
	\cacti_fixture_source_function($root . '/lib/data_query.php', $name, __NAMESPACE__);
}

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
}

function read_config_option($name, $force = false) {
	return ($name === 'data_source_trace' && !empty($GLOBALS['dqitl_trace'])) ? 'on' : '';
}

function get_data_query_array($data_query_id) {
	return $GLOBALS['dqitl_xml'];
}

function db_fetch_cell_prepared($sql, $params = array()) {
	$values = $GLOBALS['dqitl_cache'];

	if (str_contains($sql, 'COUNT(DISTINCT snmp_index)')) {
		return count(reset($values));
	}

	if (str_contains($sql, 'COUNT(DISTINCT field_value)')) {
		return count(array_unique($values[$params[2]]));
	}

	/* number of values that occur more than once */
	return count(array_filter(array_count_values($values[$params[2]]), static fn ($c) => $c > 1));
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	return array_map(static fn ($v) => array('field_value' => $v), $GLOBALS['dqitl_cache'][$params[2]]);
}

function dqitl_load(string $file) : array {
	$xml = xml2array(file_get_contents(dirname(__DIR__, 4) . '/resource/snmp_queries/' . $file));

	calculate_or_set_index_order($xml);

	return $xml;
}

test('interface.xml keeps its released sort fields although its index_order_type is numeric', function () {
	$GLOBALS['dqitl_xml']   = dqitl_load('interface.xml');
	$GLOBALS['dqitl_cache'] = array(
		'ifIndex'  => array('1', '2', '3'),
		'ifName'   => array('lo', 'eth0', 'eth1'),
		'ifDescr'  => array('lo', 'Intel eth0', 'Intel eth1'),
		'ifHwAddr' => array('00:00:00:00:00:00', '52:54:00:aa:bb:01', '52:54:00:aa:bb:02'),
	);

	expect($GLOBALS['dqitl_xml']['index_order_type'])->toBe('numeric')
		->and(get_ordered_index_type_list(1, 1))->toBe(array('ifName', 'ifDescr', 'ifHwAddr', 'ifIndex'));
});

test('host_disk.xml keeps its released sort fields although its index_order_type is numeric', function () {
	$GLOBALS['dqitl_xml']   = dqitl_load('host_disk.xml');
	$GLOBALS['dqitl_cache'] = array(
		'hrStorageIndex' => array('1', '2', '3'),
		'hrStorageDescr' => array('/', '/boot', '/var'),
	);

	expect($GLOBALS['dqitl_xml']['index_order_type'])->toBe('numeric')
		->and(get_ordered_index_type_list(1, 1))->toBe(array('hrStorageDescr', 'hrStorageIndex'));
});

test('a data query with an index_order_type but no index_order can be traced', function () {
	$GLOBALS['dqitl_xml']   = dqitl_load('idrac_battery.xml');
	$GLOBALS['dqitl_cache'] = array('batteryIndex' => array('1.1', '1.2'));
	$GLOBALS['dqitl_trace'] = true;

	expect($GLOBALS['dqitl_xml'])->toHaveKey('index_order_type')->not->toHaveKey('index_order');

	/* an undefined array key is a warning, which Cacti's error handler logs */
	set_error_handler(static function ($level, $message) {
		throw new \ErrorException($message, 0, $level);
	});

	try {
		expect(get_ordered_index_type_list(1, 1))->toBeArray();
	} finally {
		restore_error_handler();
		$GLOBALS['dqitl_trace'] = false;
	}
});
