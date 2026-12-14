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

use DataDebugSqliteRuntime;
use PDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 2) . '/Helpers/DataDebugSqliteRuntime.php';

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

	return DataDebugSqliteRuntime::translate($text, $args);
}

function __esc(string $text) : string {
	$args = func_get_args();
	array_shift($args);

	return html_escape(DataDebugSqliteRuntime::translate($text, $args));
}

function cacti_sizeof($value) : int {
	return is_countable($value) ? count($value) : 0;
}

function read_config_option(string $name) : string {
	return $name === 'graph_auth_method' ? (string) $GLOBALS['graph_auth_method'] : '';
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

$db = DataDebugSqliteRuntime::open('sqlite::memory:');
DataDebugSqliteRuntime::createGroupPermsSchema($db);
DataDebugSqliteRuntime::seedDefaultGroupPermsData($db);

function graphs(PDO $db, array $policies, int $method, bool $granted_only) : array {
	$sql_where = 'WHERE (gtg.local_graph_id > 0)';

	if ($granted_only) {
		$sql_where = get_policy_where($method, $policies, $sql_where);
	}

	$details = get_policy_join_select($policies);
	$sql     = DataDebugSqliteRuntime::buildGraphPermsSql($details, $sql_where);

	return DataDebugSqliteRuntime::fetchAll($sql, $db);
}

$disabled_policies = DataDebugSqliteRuntime::fetchGroupPolicies($db, 4);
check($disabled_policies === array(), 'disabled group produces an empty policy list');

$all     = graphs($db, $disabled_policies, 1, false);
$all_ids = array_map('intval', array_column($all, 'local_graph_id'));
check($all_ids === array(10, 11) && array_key_exists('graph1', $all[0]) && $all[0]['graph1'] === null, 'a group without a policy lists every graph with a valid select list');

$perm_disabled = get_permission_string($all[0], $disabled_policies);
check($perm_disabled === 'Unknown', 'a disabled group with no policy renders Unknown for listed graphs');

foreach (array(1, 2, 3, 4) as $method) {
	check(graphs($db, $disabled_policies, $method, true) === array(), 'a group without a policy is granted no graph under policy method ' . $method);
}

check(get_policy_where(1, array(), '') === 'WHERE 1 = 0', 'the filter for no policy starts a where clause');
check(get_policy_where(1, array(), 'WHERE (gtg.local_graph_id > 0)') === 'WHERE (gtg.local_graph_id > 0) AND 1 = 0', 'the filter for no policy extends an existing where clause');

$enabled_policies = DataDebugSqliteRuntime::fetchGroupPolicies($db, 3);
$granted          = graphs($db, $enabled_policies, 1, true);
$granted_ids      = array_map('intval', array_column($granted, 'local_graph_id'));
check($granted_ids === array(10) && (int) $granted[0]['graph1'] === 3, 'an enabled group still reports its own permissions');

$perm_enabled = get_permission_string($granted[0], $enabled_policies);
check(strpos($perm_enabled, "class='accessGranted'") !== false, 'an enabled group renders Granted for its permitted graph');

$user_policies = array(
	array('id' => 7, 'type' => 'user', 'name' => 'operator', 'policy_graphs' => 2, 'policy_hosts' => 2, 'policy_graph_templates' => 2)
);
$user_granted = graphs($db, $user_policies, 1, true);
$user_ids     = array_map('intval', array_column($user_granted, 'local_graph_id'));
check($user_ids === array(11) && (int) $user_granted[0]['graph1'] === 7, 'user policies continue to grant explicitly permitted graphs');

print json_encode(array('passed' => $GLOBALS['passed']), JSON_THROW_ON_ERROR) . "\n";
