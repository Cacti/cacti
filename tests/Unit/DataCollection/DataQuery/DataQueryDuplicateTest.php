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

function db_begin_transaction() {
	$GLOBALS['dqdup_tx'][] = 'begin';

	return empty($GLOBALS['dqdup_begin_fails']);
}

function db_commit_transaction() {
	$GLOBALS['dqdup_tx'][] = 'commit';

	return empty($GLOBALS['dqdup_commit_fails']);
}

function db_rollback_transaction() {
	$GLOBALS['dqdup_tx'][] = 'rollback';

	return true;
}

/* the composite-key table has no auto-increment id, so sql_save() cannot report its result */
function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['dqdup_saved'][] = array('snmp_query_graph_rrd', $params);

	return !in_array('snmp_query_graph_rrd', $GLOBALS['dqdup_fail'], true);
}

function dqdup_tables() : array {
	return array_column($GLOBALS['dqdup_saved'], 0);
}

beforeEach(function () {
	$GLOBALS['dqdup_saved'] = array();
	$GLOBALS['dqdup_fail']  = array();
	$GLOBALS['dqdup_tx']    = array();
	$GLOBALS['dqdup_begin_fails']  = false;
	$GLOBALS['dqdup_commit_fails'] = false;

	/* the connection the function looks at for a transaction of the caller; the previous values
	 * are put back after each test, so later tests do not read settings from a database */
	$this->dqdupDatabaseGlobals = array();

	foreach (array('database_hostname', 'database_port', 'database_default', 'database_sessions') as $name) {
		$this->dqdupDatabaseGlobals[$name] = array_key_exists($name, $GLOBALS) ? array($GLOBALS[$name]) : array();
	}

	$GLOBALS['database_hostname'] = 'localhost';
	$GLOBALS['database_port']     = '3306';
	$GLOBALS['database_default']  = 'cacti';
	$GLOBALS['database_sessions'] = array('localhost:3306:cacti' => new class {
		public $in = false;

		public function inTransaction() {
			return $this->in;
		}
	});
	$GLOBALS['dqdup_rows']  = array(
		'snmp_query'       => array(7 => array('id' => 7, 'name' => 'SNMP - Interface Statistics', 'hash' => 'old')),
		'snmp_query_graph' => array(),
		'snmp_query_graph_rrd'    => array(),
		'snmp_query_graph_rrd_sv' => array(),
		'snmp_query_graph_sv'     => array(),
	);
});

afterEach(function () {
	foreach ($this->dqdupDatabaseGlobals as $name => $previous) {
		if (count($previous)) {
			$GLOBALS[$name] = $previous[0];
		} else {
			unset($GLOBALS[$name]);
		}
	}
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

function dqdup_full_graph() {
	$GLOBALS['dqdup_rows']['snmp_query_graph'][7]       = array(array('id' => 3, 'snmp_query_id' => 7, 'name' => 'In/Out Bits'));
	$GLOBALS['dqdup_rows']['snmp_query_graph_rrd'][3]    = array(array('snmp_query_graph_id' => 3, 'data_template_id' => 5, 'data_template_rrd_id' => 9, 'snmp_field_name' => 'ifInOctets'));
	$GLOBALS['dqdup_rows']['snmp_query_graph_rrd_sv'][3] = array(array('id' => 1, 'snmp_query_graph_id' => 3, 'data_template_id' => 5, 'sequence' => 1, 'field_name' => 'title', 'text' => '|host_description|'));
	$GLOBALS['dqdup_rows']['snmp_query_graph_sv'][3]     = array(array('id' => 2, 'snmp_query_graph_id' => 3, 'sequence' => 1, 'field_name' => 'title', 'text' => '|query_ifName|'));
}

test('a complete duplicate is committed in one transaction', function () {
	dqdup_full_graph();

	expect(data_query_duplicate(7, 'Clone'))->toBe(101)
		->and(dqdup_tables())->toBe(array('snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv'))
		->and($GLOBALS['dqdup_tx'])->toBe(array('begin', 'commit'));
});

test('a failed save at any level rolls the whole duplicate back', function (string $table) {
	dqdup_full_graph();
	$GLOBALS['dqdup_fail'] = array($table);

	expect(data_query_duplicate(7, 'Clone'))->toBeFalse()
		->and($GLOBALS['dqdup_tx'])->toBe(array('begin', 'rollback'));
})->with(array('snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv'));

test('a transaction that cannot start saves nothing', function () {
	$GLOBALS['dqdup_begin_fails'] = true;

	expect(data_query_duplicate(7, 'Clone'))->toBeFalse()
		->and($GLOBALS['dqdup_saved'])->toBe(array());
});

test('a commit that fails rolls the duplicate back and returns false', function () {
	dqdup_full_graph();
	$GLOBALS['dqdup_commit_fails'] = true;

	expect(data_query_duplicate(7, 'Clone'))->toBeFalse()
		->and($GLOBALS['dqdup_tx'])->toBe(array('begin', 'commit', 'rollback'));
});

test('a caller that already has a transaction keeps ownership of it', function () {
	dqdup_full_graph();
	$GLOBALS['database_sessions']['localhost:3306:cacti']->in = true;

	expect(data_query_duplicate(7, 'Clone'))->toBe(101)
		->and($GLOBALS['dqdup_tx'])->toBe(array());
});

test('a failed save inside the transaction of a caller returns false and leaves the rollback to it', function (string $table) {
	dqdup_full_graph();
	$GLOBALS['database_sessions']['localhost:3306:cacti']->in = true;
	$GLOBALS['dqdup_fail'] = array($table);

	expect(data_query_duplicate(7, 'Clone'))->toBeFalse()
		->and($GLOBALS['dqdup_tx'])->toBe(array());
})->with(array('snmp_query', 'snmp_query_graph', 'snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'snmp_query_graph_sv'));
