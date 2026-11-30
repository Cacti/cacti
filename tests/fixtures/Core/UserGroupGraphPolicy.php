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

namespace Cacti\Test\UserGroupGraphPolicy;

use PDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Builds the Graph Perms query of a user group (user_group_admin.php) from the
 * policy helpers in lib/auth.php, loaded unchanged with their original line
 * numbers, and runs it on SQLite. A disabled group has no policy: the query
 * must stay valid and must grant no graph.
 */

$root = dirname(__DIR__, 3);

$GLOBALS['passed']            = 0;
$GLOBALS['graph_auth_method'] = 1;

function __(string $text) : string {
	$args = func_get_args();
	array_shift($args);

	return empty($args) ? $text : vsprintf($text, $args);
}

function __esc(string $text) : string {
	$args = func_get_args();

	return html_escape(call_user_func_array(__NAMESPACE__ . '\\__', $args));
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function read_config_option(string $name) : string {
	if ($name === 'graph_auth_method') {
		return (string) $GLOBALS['graph_auth_method'];
	}

	return '';
}

function read_user_setting(string $name, $default = false) {
	return $default;
}

function get_request_var(string $name) : string {
	return '';
}

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['passed']++;
}

\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'get_policy_join_select', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'get_policy_where', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/auth.php', 'get_permission_string', __NAMESPACE__);

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE user_auth_group (id INTEGER PRIMARY KEY, name TEXT, enabled TEXT, policy_graphs INTEGER, policy_hosts INTEGER, policy_graph_templates INTEGER)');
$db->exec('CREATE TABLE graph_templates_graph (local_graph_id INTEGER, graph_template_id INTEGER, title_cache TEXT, width INTEGER, height INTEGER)');
$db->exec('CREATE TABLE graph_local (id INTEGER, host_id INTEGER, graph_template_id INTEGER, snmp_index TEXT, snmp_query_id INTEGER)');
$db->exec('CREATE TABLE graph_templates (id INTEGER, name TEXT)');
$db->exec('CREATE TABLE host (id INTEGER, description TEXT, disabled TEXT, deleted TEXT)');
$db->exec('CREATE TABLE user_auth_group_perms (group_id INTEGER, item_id INTEGER, type INTEGER)');
$db->exec('CREATE TABLE user_auth_perms (user_id INTEGER, item_id INTEGER, type INTEGER)');

$db->exec("INSERT INTO user_auth_group VALUES (3, 'Operators', 'on', 2, 2, 2), (4, 'Disabled Ops', '', 2, 2, 2)");
$db->exec("INSERT INTO host VALUES (1, 'router', '', '')");
$db->exec("INSERT INTO graph_templates VALUES (5, 'Traffic')");
$db->exec("INSERT INTO graph_local VALUES (10, 1, 5, '', 0), (11, 1, 5, '', 0)");
$db->exec("INSERT INTO graph_templates_graph VALUES (10, 5, 'router - eth0', 500, 120), (11, 5, 'router - eth1', 500, 120)");
$db->exec('INSERT INTO user_auth_group_perms VALUES (3, 10, 1), (4, 10, 1)');
$db->exec('INSERT INTO user_auth_perms VALUES (7, 11, 1)');

function group_policies(PDO $db, int $group_id) : array {
	$stmt = $db->prepare("SELECT uag.id, 'group' AS type, uag.name,
		uag.policy_graphs, uag.policy_hosts, uag.policy_graph_templates
		FROM user_auth_group AS uag
		WHERE uag.enabled = 'on'
		AND uag.id = ?");
	$stmt->execute(array($group_id));

	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function graphs(PDO $db, array $policies, int $method, bool $granted_only) : array {
	$sql_where = 'WHERE (gtg.local_graph_id > 0)';

	if ($granted_only) {
		$sql_where = get_policy_where($method, $policies, $sql_where);
	}

	$details = get_policy_join_select($policies);

	return $db->query("SELECT gtg.local_graph_id, h.description,
		h.disabled, h.deleted, gt.name AS template_name,
		gtg.title_cache, gtg.width, gtg.height, gl.snmp_index, gl.snmp_query_id, {$details['sql_select']}
		FROM graph_templates_graph AS gtg
		INNER JOIN graph_local AS gl
		ON gl.id = gtg.local_graph_id
		LEFT JOIN graph_templates AS gt
		ON gt.id = gl.graph_template_id
		LEFT JOIN host AS h
		ON h.id = gl.host_id
		{$details['sql_join']}
		$sql_where
		ORDER BY gtg.title_cache")->fetchAll(PDO::FETCH_ASSOC);
}

$disabled_policies = group_policies($db, 4);
check($disabled_policies === array(), 'disabled group produces an empty policy list');

$all = graphs($db, $disabled_policies, 1, false);
$all_ids = array_map('intval', array_column($all, 'local_graph_id'));
check($all_ids === array(10, 11) && array_key_exists('graph1', $all[0]) && $all[0]['graph1'] === null, 'a group without a policy lists every graph with a valid select list');

$perm_disabled = get_permission_string($all[0], $disabled_policies);
check($perm_disabled === 'Unknown', 'a disabled group with no policy renders Unknown for listed graphs');

foreach (array(1, 2, 3, 4) as $method) {
	check(graphs($db, $disabled_policies, $method, true) === array(), 'a group without a policy is granted no graph under policy method ' . $method);
}

check(get_policy_where(1, array(), '') === 'WHERE 1 = 0', 'the filter for no policy starts a where clause');
check(get_policy_where(1, array(), 'WHERE (gtg.local_graph_id > 0)') === 'WHERE (gtg.local_graph_id > 0) AND 1 = 0', 'the filter for no policy extends an existing where clause');

$enabled_policies = group_policies($db, 3);
$granted = graphs($db, $enabled_policies, 1, true);
$granted_ids = array_map('intval', array_column($granted, 'local_graph_id'));
check($granted_ids === array(10) && (int) $granted[0]['graph1'] === 3, 'an enabled group still reports its own permissions');

$perm_enabled = get_permission_string($granted[0], $enabled_policies);
check(strpos($perm_enabled, "class='accessGranted'") !== false, 'an enabled group renders Granted for its permitted graph');

$user_policies = array(
	array('id' => 7, 'type' => 'user', 'name' => 'operator', 'policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2)
);
$user_granted = graphs($db, $user_policies, 1, true);
$user_ids = array_map('intval', array_column($user_granted, 'local_graph_id'));
check($user_ids === array(11) && (int) $user_granted[0]['graph1'] === 7, 'user policies continue to grant explicitly permitted graphs');

print json_encode(array('passed' => $GLOBALS['passed']), JSON_THROW_ON_ERROR) . "\n";
