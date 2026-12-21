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
 * Runs the unchanged form_actions() of host.php, with the device permission
 * functions of lib/auth.php, against a real MariaDB database built from
 * cacti.sql, and prints the devices the bulk action was applied to.
 * Run only against a disposable server with CREATE DATABASE permission.
 *
 *   php DeviceBulkActionsMariaDb.php <user id> <action> <device id,...>
 *
 *   FILTER_DB_HOST, FILTER_DB_PORT, FILTER_DB_USER, FILTER_DB_PASSWORD
 *
 * Every user hides disabled devices. Devices 2 and 6 are disabled. User 1 may
 * use every device; user 5 may use devices 3 and 6 by its own permissions, and
 * user 7 device 6 only through group 1. Neither may use device 2.
 */

if (PHP_SAPI !== 'cli' || $argc !== 4) {
	exit(2);
}

$root = dirname(__DIR__, 3);

chdir($root);

function __($text, ...$args) {
	return count($args) ? vsprintf($text, $args) : $text;
}

require $root . '/include/global_constants.php';
require $root . '/lib/database.php';
require $root . '/lib/functions.php';
require $root . '/lib/auth.php';
require $root . '/lib/html_utility.php';
require $root . '/tests/Helpers/SourceSlice.php';

/* host.php runs its page when included, so load only the function */
cacti_fixture_source_function($root . '/host.php', 'form_actions', '');

$GLOBALS['applied'] = array();

function api_plugin_hook_function($name, $data = null) {
	return $data;
}

function api_plugin_hook($name) {
}

function csrf_require_post() {
}

function snmpagent_device_action_bottom($data) {
}

function api_device_enable_devices($device_ids) {
	$GLOBALS['applied'][] = array('enable', $device_ids);
}

function api_device_remove_multi($device_ids, $delete_type = 2) {
	$GLOBALS['applied'][] = array('delete', $device_ids);
}

$database_hostname = getenv('FILTER_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('FILTER_DB_PORT') ?: '3306';
$database_default  = 'cacti_bulk_' . bin2hex(random_bytes(8));
$database_username = getenv('FILTER_DB_USER') ?: 'root';
$database_password = getenv('FILTER_DB_PASSWORD') ?: '';
$database_type     = 'mysql';
$database_ssl      = false;

$db = new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4", $database_username, $database_password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db->exec("CREATE DATABASE `$database_default`");

/* form_actions() ends with exit, so report and clean up on shutdown */
register_shutdown_function(static function () use ($db, $database_default) {
	$db->exec("DROP DATABASE `$database_default`");

	print json_encode(array('applied' => $GLOBALS['applied']));
});

$db->exec("USE `$database_default`");
$db->exec(file_get_contents($root . '/cacti.sql'));

$database_sessions      = array("$database_hostname:$database_port:$database_default" => $db);
$database_total_queries = 0;
$config                 = array('is_web' => false, 'poller_id' => 1, 'base_path' => $root, 'url_path' => '/');
$settings_user          = array();

$db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1')");
$db->exec("INSERT INTO host (id, poller_id, site_id, host_template_id, description, hostname, disabled, deleted) VALUES
	(2, 1, 0, 0, 'OTHER-DISABLED', '192.0.2.2', 'on', ''),
	(3, 1, 0, 0, 'ENABLED-DEVICE', '192.0.2.3', '', ''),
	(6, 1, 0, 0, 'DISABLED-DEVICE', '192.0.2.6', 'on', '')");
$db->exec("INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
	(5, 'operator', '', 0, 'Operator', 'on', 2, 2, 2, 2),
	(7, 'grouped', '', 0, 'Grouped', 'on', 2, 2, 2, 2)");
$db->exec("INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (5, 3, 3), (5, 6, 3)");
$db->exec("INSERT INTO user_auth_group (id, name, description, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES (1, 'devices', 'devices', 'on', 2, 2, 2, 2)");
$db->exec("INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 7)");
$db->exec("INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (1, 6, 3)");
$db->exec("INSERT INTO settings_user (user_id, name, value) VALUES (1, 'hide_disabled', 'on'), (5, 'hide_disabled', 'on'), (7, 'hide_disabled', 'on')");

$_SESSION = array('sess_user_id' => (int) $argv[1]);

set_request_var('drp_action', $argv[2]);
set_request_var('selected_items', serialize(explode(',', $argv[3])));

form_actions();
