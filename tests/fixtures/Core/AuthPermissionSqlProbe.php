<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Runs the permission listings of lib/auth.php, unchanged, against a
 * disposable MariaDB database built from cacti.sql, so the SQL they build is
 * executed rather than read. Any SQL error ends the probe.
 *
 * Users: 1 may view everything; 5 is denied by default and allowed graph 1
 * and device 2 (graph and device exceptions); 6 is allowed by default with
 * the device exceptions the scenario gives.
 */

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/LifecycleDatabase.php';

if (!lifecycle_db_available()) {
	print json_encode(['skipped' => true]);

	exit(0);
}

require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

$config = ['is_web' => false];

set_error_handler(static function ($errno, $message, $file, $line) {
	throw new ErrorException($message, 0, $errno, $file, $line);
});

function cacti_log($message, $output = false, $facility = 'CMDPHP', $level = '') {
	$GLOBALS['logged'][] = $message;
}
function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('SQL failure: ' . implode(' | ', $GLOBALS['logged'] ?? []));
}
function read_config_option($name, $force = false) {
	return $GLOBALS['options'][$name] ?? '';
}
function read_user_setting($name, $default = false, $force = false, $user = 0) {
	return '';
}
function auth_valid_user($user_id) {
	return true;
}
function get_total_row_data($user_id, $sql, $sql_params = array(), $class = '', $timeout = 86400) {
	return db_fetch_cell_prepared($sql, $sql_params);
}
function __($text, ...$args) {
	return vsprintf($text, $args);
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'array_rekey', 'clean_up_lines', 'get_guest_account'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

foreach (['get_allowed_branches', 'get_allowed_trees', 'get_allowed_devices', 'get_allowed_graphs', 'get_filled_tree_branches',
	'get_simple_device_perms', 'get_simple_graph_perms', 'get_fully_simple_perms', 'get_policies', 'get_policy_where'] as $function) {
	cacti_fixture_source_function($root . '/lib/auth.php', $function, '');
}

$pdo = lifecycle_db_open($root, [
	'user_auth', 'user_auth_perms', 'user_auth_group', 'user_auth_group_members', 'user_auth_group_perms',
	'graph_tree', 'graph_tree_items', 'host', 'host_template', 'sites', 'graph_local', 'graph_templates_graph', 'graph_templates',
]);

$pdo->exec("INSERT INTO user_auth (id, username, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
	(1, 'admin', 1, 1, 1, 1), (3, 'guest', 2, 2, 2, 2), (5, 'restricted', 2, 1, 2, 2), (6, 'exceptions', 2, 1, 1, 1)");
$pdo->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (5, 1, 1), (5, 2, 3)');

$pdo->exec("INSERT INTO host (id, description, hostname, disabled) VALUES (2, 'dev2', 'dev2', ''), (3, 'dev3', 'dev3', 'on')");
$pdo->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (1, 2, 0), (2, 3, 0), (3, 0, 0)');
$pdo->exec("INSERT INTO graph_templates_graph (local_graph_id, title_cache) VALUES (1, 'g1'), (2, 'g2'), (3, 'g3')");

$pdo->exec("INSERT INTO graph_tree (id, enabled, name, sequence) VALUES (1, 'on', 'Tree', 1)");
$pdo->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, local_graph_id, title, host_id) VALUES
	(20, 0, 1, 1, 0, 'Holds a graph', 0), (30, 20, 1, 1, 1, '', 0),
	(21, 0, 2, 1, 0, 'Holds a device', 0), (31, 21, 1, 1, 0, '', 2),
	(22, 0, 3, 1, 0, 'Empty', 0),
	(32, 0, 4, 1, 0, '', 3)");

$scenario = $argv[1] ?? '';
$result   = [];

switch ($scenario) {
	case 'branches':
		/* the filters lib/html_reports.php passes */
		foreach ([1, 0] as $auth_method) {
			$GLOBALS['options'] = ['auth_method' => $auth_method, 'graph_auth_method' => 1];

			foreach ([1, 5, -1] as $user_id) {
				foreach (['gt.id=1', 'gt.id=1 AND gti.id=21'] as $sql_where) {
					$_SESSION = ['sess_user_id' => $user_id];
					$total    = 0;
					$rows     = get_allowed_branches($sql_where, 'name', '', $total, $user_id);

					$result["auth $auth_method user $user_id $sql_where"] = [array_column($rows, 'name'), (int) $total];
				}
			}
		}

		break;
	case 'guest_type':
		$GLOBALS['options'] = ['guest_user' => 'guest'];

		$guest = get_guest_account();
		$user  = db_fetch_row_prepared('SELECT * FROM user_auth WHERE id = ?', array(3));

		/* auth_login.php keeps the id of the row it signed in, include/auth.php compares it */
		$_SESSION = ['sess_user_id' => $user['id']];

		$result = [
			'guest'       => $guest,
			'session'     => $_SESSION['sess_user_id'],
			'same'        => get_guest_account() === $_SESSION['sess_user_id'],
			'php_version' => PHP_VERSION_ID >= 80100,
		];

		break;
	case 'hostless_graphs':
		foreach ([2, 3] as $graph_auth_method) {
			foreach (['no device exception' => [], 'device 3 excepted' => [3]] as $label => $hosts) {
				$GLOBALS['options'] = ['auth_method' => 1, 'graph_auth_method' => $graph_auth_method];
				$_SESSION           = ['sess_user_id' => 6];

				$pdo->exec('DELETE FROM user_auth_perms WHERE user_id = 6');

				foreach ($hosts as $host) {
					$pdo->exec("INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (6, $host, 3)");
				}

				$total = 0;

				$result["graph_auth_method $graph_auth_method, $label"] = array_map('intval', array_column(get_allowed_graphs('', 'gl.id', '', $total, 6), 'local_graph_id'));
			}
		}

		break;
	default:
		throw new RuntimeException('unknown scenario ' . $scenario);
}

print json_encode($result);
