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
	$db = new PDO('sqlite::memory:');
	$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

	$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
	$db->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER, graph_template_id INTEGER, title_cache TEXT, width INTEGER, height INTEGER)');
	$db->exec('CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER, snmp_index TEXT, snmp_query_id INTEGER)');
	$db->exec('CREATE TABLE graph_templates (id INTEGER, name TEXT)');
	$db->exec('CREATE TABLE host (id INTEGER, description TEXT, disabled TEXT, deleted TEXT)');
	$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
	$db->exec('CREATE TABLE data_debug (id INTEGER PRIMARY KEY, datasource INTEGER, done INTEGER, info TEXT, issue TEXT)');

	$db->exec("INSERT INTO user_auth_group VALUES (3, 'Operators', 'on', 2, 2, 2), (4, 'Disabled Ops', '', 2, 2, 2)");
	$db->exec("INSERT INTO host VALUES (1, 'router', '', '')");
	$db->exec("INSERT INTO graph_templates VALUES (5, 'Traffic')");
	$db->exec("INSERT INTO graph_local VALUES (10, 1, 5, '', 0), (11, 1, 5, '', 0)");
	$db->exec("INSERT INTO graph_templates_graph VALUES (10, 5, 'router - eth0', 500, 120), (11, 5, 'router - eth1', 500, 120)");
	$db->exec('INSERT INTO user_auth_group_perms VALUES (3, 10, 1), (4, 10, 1)');

	$stmt = $db->prepare('INSERT INTO data_debug (id, datasource, done, info, issue) VALUES (?, ?, ?, ?, ?)');
	$stmt->execute(array(
		1,
		12,
		1,
		serialize(array(
			'last_result' => array('in' => '100', 'out' => '<b>&200'),
			'rrd_match'   => 1
		)),
		''
	));

	/* Query disabled group policies as user_group_admin.php does */
	$disabledPolicies = $db->query("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
		FROM user_auth_group AS uag
		WHERE uag.enabled = 'on'
		AND uag.id = 4")->fetchAll(PDO::FETCH_ASSOC);

	expect($disabledPolicies)->toBe(array());

	$details  = get_policy_join_select($disabledPolicies);
	$sqlWhere = get_policy_where(1, $disabledPolicies, 'WHERE (gtg.local_graph_id > 0)');

	$grantedRows = $db->query("SELECT gtg.local_graph_id, {$details['sql_select']}
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl ON gl.id = gtg.local_graph_id
		LEFT JOIN host AS h ON h.id = gl.host_id
		{$details['sql_join']}
		$sqlWhere")->fetchAll(PDO::FETCH_ASSOC);

	expect($grantedRows)->toBe(array());

	/* Query stored data_debug row from SQLite and format through lib/dsdebug.php */
	$debugRow = $db->query('SELECT * FROM data_debug WHERE datasource = 12')->fetch(PDO::FETCH_ASSOC);
	$debugRow['info'] = unserialize($debugRow['info'], array('allowed_classes' => false));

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
