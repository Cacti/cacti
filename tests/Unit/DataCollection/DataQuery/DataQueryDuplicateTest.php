<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\DataQueryDuplicate;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/data_query.php', 'data_query_duplicate', __NAMESPACE__);

function cacti_sizeof($array) {
	return is_array($array) ? count($array) : 0;
}

function generate_hash() {
	return 'hash' . count($GLOBALS['dqdup_saved']);
}

function db_fetch_row_prepared($sql, $params = array()) {
	return $GLOBALS['dqdup_rows']['snmp_query'][$params[0]] ?? array();
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	foreach (array('snmp_query_graph_rrd_sv', 'snmp_query_graph_rrd', 'snmp_query_graph_sv', 'snmp_query_graph') as $table) {
		if (str_contains($sql, 'FROM ' . $table . "\n")) {
			return $GLOBALS['dqdup_rows'][$table][$params[0]] ?? array();
		}
	}

	return array();
}

/* ids start at 100; a table listed in dqdup_fail refuses the save */
function sql_save($array_items, $table_name) {
	$GLOBALS['dqdup_saved'][] = array($table_name, $array_items);

	if (in_array($table_name, $GLOBALS['dqdup_fail'], true)) {
		return false;
	}

	return 100 + count($GLOBALS['dqdup_saved']);
}

function dqdup_tables() : array {
	return array_column($GLOBALS['dqdup_saved'], 0);
}

beforeEach(function () {
	$GLOBALS['dqdup_saved'] = array();
	$GLOBALS['dqdup_fail']  = array();
	$GLOBALS['dqdup_rows']  = array(
		'snmp_query'       => array(7 => array('id' => 7, 'name' => 'SNMP - Interface Statistics', 'hash' => 'old')),
		'snmp_query_graph' => array(),
	);
});

test('a data query without graph templates is duplicated and its id returned', function () {
	$id = data_query_duplicate(7, 'Copy of <dataquery_name>');

	expect($id)->toBe(101)
		->and(dqdup_tables())->toBe(array('snmp_query'))
		->and($GLOBALS['dqdup_saved'][0][1]['name'])->toBe('Copy of SNMP - Interface Statistics');
});

test('a data query with a graph template returns the new id and copies the graph', function () {
	$GLOBALS['dqdup_rows']['snmp_query_graph'][7] = array(array('id' => 3, 'snmp_query_id' => 7, 'name' => 'In/Out Bits'));

	$id = data_query_duplicate(7, 'Clone');

	expect($id)->toBe(101)
		->and(dqdup_tables())->toBe(array('snmp_query', 'snmp_query_graph'))
		->and($GLOBALS['dqdup_saved'][1][1]['snmp_query_id'])->toBe(101);
});

test('a failed save of the data query returns false and copies no children', function () {
	$GLOBALS['dqdup_fail'] = array('snmp_query');
	$GLOBALS['dqdup_rows']['snmp_query_graph'][7] = array(array('id' => 3, 'snmp_query_id' => 7, 'name' => 'In/Out Bits'));

	expect(data_query_duplicate(7, 'Clone'))->toBeFalse()
		->and(dqdup_tables())->toBe(array('snmp_query'));
});

test('a failed save of a graph template link returns false', function () {
	$GLOBALS['dqdup_fail'] = array('snmp_query_graph');
	$GLOBALS['dqdup_rows']['snmp_query_graph'][7] = array(array('id' => 3, 'snmp_query_id' => 7, 'name' => 'In/Out Bits'));

	expect(data_query_duplicate(7, 'Clone'))->toBeFalse()
		->and(dqdup_tables())->toBe(array('snmp_query', 'snmp_query_graph'));
});

test('an unknown data query returns false', function () {
	expect(data_query_duplicate(99, 'Clone'))->toBeFalse()
		->and($GLOBALS['dqdup_saved'])->toBe(array());
});
