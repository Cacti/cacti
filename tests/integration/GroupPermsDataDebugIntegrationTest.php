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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

if (!function_exists('__')) {
	function __() {
		$args   = func_get_args();
		$format = array_shift($args);

		return $args ? vsprintf($format, $args) : $format;
	}
}

require_once dirname(__DIR__) . '/Helpers/IsolatedProbe.php';
require_once dirname(__DIR__) . '/Helpers/DataDebugSqliteRuntime.php';
require_once dirname(__DIR__, 2) . '/lib/auth.php';
require_once dirname(__DIR__, 2) . '/lib/dsdebug.php';

test('DataDebugView probe verifies data_debug.php view rendering and dsdebug_poller_bottom against SQLite', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__) . '/fixtures/Core/DataDebugView.php');

	expect($verdict['passed'])->toBe(21);
});

test('UserGroupGraphPolicy probe verifies lib/auth.php policy helpers against SQLite', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__) . '/fixtures/Core/UserGroupGraphPolicy.php');

	expect($verdict['passed'])->toBe(12);
});

test('lib/auth.php and lib/dsdebug.php integrate cleanly against SQLite PDO', function () {
	$db = DataDebugSqliteRuntime::open('sqlite::memory:');
	DataDebugSqliteRuntime::createGroupPermsSchema($db);
	DataDebugSqliteRuntime::createDataDebugSchema($db);
	DataDebugSqliteRuntime::seedDefaultGroupPermsData($db);

	DataDebugSqliteRuntime::executePrepared(
		'INSERT INTO data_debug (id, started, done, user, datasource, info, issue) VALUES (?, ?, ?, ?, ?, ?, ?)',
		array(
			1,
			time(),
			1,
			1,
			12,
			serialize(array(
				'last_result' => array('in' => '100', 'out' => '<b>&200'),
				'rrd_match'   => 1
			)),
			''
		),
		$db
	);

	/* Query disabled group policies as user_group_admin.php does */
	$disabledPolicies = DataDebugSqliteRuntime::fetchGroupPolicies($db, 4);
	expect($disabledPolicies)->toBe(array());

	$details  = get_policy_join_select($disabledPolicies);
	$sqlWhere = get_policy_where(1, $disabledPolicies, 'WHERE (gtg.local_graph_id > 0)');
	$sql      = DataDebugSqliteRuntime::buildGraphPermsSql($details, $sqlWhere);

	expect(DataDebugSqliteRuntime::fetchAll($sql, $db))->toBe(array());

	/* Query stored data_debug row from SQLite and format through lib/dsdebug.php */
	$debugRow = DataDebugSqliteRuntime::fetchRowPrepared('SELECT * FROM data_debug WHERE datasource = ?', array(12), $db);
	$debugRow['info'] = DataDebugSqliteRuntime::safeUnserialize($debugRow['info']);

	$pollerLines = array();

	foreach ($debugRow['info']['last_result'] as $metric => $val) {
		$pollerLines[] = $metric . ' = ' . $val;
	}

	list($cellHtml, $cellTitle) = dsdebug_format_value(implode("\n", $pollerLines));

	expect($cellHtml)->toBe("in = 100<br>\nout = &lt;b&gt;&amp;200")
		->and($cellTitle)->toBe($cellHtml)
		->and(dsdebug_repair_status($debugRow))->toBe('No Repair Recommendations')
		->and(dsdebug_repair_status(array('done' => 0, 'info' => array('rrd_match' => ''))))->toBe('Waiting on Data Source Check to Complete');
});

test('end-to-end HTTP test verifies data_debug.php rendering and group graph policies over loopback HTTP', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__) . '/e2e/group_perms_data_debug_http.php');

	expect($verdict['passed'])->toBe(32);
});
