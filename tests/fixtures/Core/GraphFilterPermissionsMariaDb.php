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
 * Runs the unchanged Location and Site filter code, and the device name of
 * the console page headers, against a real MariaDB
 * database built from cacti.sql, for users whose device permissions come from
 * their own policy, from a user group, or from the default allow policy.
 * Run only against a disposable server with CREATE DATABASE permission.
 *
 *   FILTER_DB_HOST, FILTER_DB_PORT, FILTER_DB_USER, FILTER_DB_PASSWORD
 */

if (PHP_SAPI !== 'cli') {
	exit;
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
require $root . '/lib/html.php';
require $root . '/tests/Helpers/SourceSlice.php';

/* lib/html_reports.php builds its forms when included, so load only the function */
cacti_fixture_source_function($root . '/lib/html_reports.php', 'reports_item_sites', '');

function api_plugin_hook_function($name, $data = null) {
	return $data;
}

function api_plugin_hook($name) {
}

$database_hostname = getenv('FILTER_DB_HOST') ?: '127.0.0.1';
$database_port     = getenv('FILTER_DB_PORT') ?: '3306';
$database_default  = 'cacti_filter_' . bin2hex(random_bytes(8));
$database_username = getenv('FILTER_DB_USER') ?: 'root';
$database_password = getenv('FILTER_DB_PASSWORD') ?: '';
$database_type     = 'mysql';
$database_ssl      = false;

$db = new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4", $database_username, $database_password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$db->exec("CREATE DATABASE `$database_default`");

register_shutdown_function(static function () use ($db, $database_default) {
	$db->exec("DROP DATABASE `$database_default`");
});

$db->exec("USE `$database_default`");
$db->exec(file_get_contents($root . '/cacti.sql'));

$database_sessions      = array("$database_hostname:$database_port:$database_default" => $db);
$database_total_queries = 0;
$config                 = array('is_web' => false, 'poller_id' => 1, 'base_path' => $root, 'url_path' => '/');
/* read_default_user_setting() walks this; the fixture does not load include/global_settings.php */
$settings_user          = array();
$passed                 = 0;

function check($condition, $message) {
	if (!$condition) {
		fwrite(STDERR, 'FAIL: ' . $message . PHP_EOL);
		exit(1);
	}

	$GLOBALS['passed']++;
}

/*
 * Site 3 and device 2 are hidden from both restricted users. User 5 may view
 * device 3 by an exception of its own Deny policy; user 6 may view device 4
 * only through group 1, whose device policy is Deny with that exception.
 */
$db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1')");
$db->exec('DELETE FROM sites');
$db->exec("INSERT INTO sites (id, name) VALUES (3, 'SECRET-SITE-PROD'), (4, 'ALLOWED-SITE'), (5, 'EMPTY-SITE')");
$db->exec("INSERT INTO host (id, poller_id, site_id, host_template_id, description, hostname, location, disabled, deleted) VALUES
	(2, 1, 3, 0, 'SECRET-DEVICE-TWO', '192.0.2.2', 'SECRET-LOC-DC1', '', ''),
	(3, 1, 4, 0, 'ALLOWED-DEVICE', '192.0.2.3', 'ALLOWED-LOC', '', ''),
	(4, 1, 4, 0, 'GROUP-DEVICE', '192.0.2.4', 'GROUP-LOC', '', ''),
	(5, 1, 3, 0, 'NO-LOCATION', '192.0.2.5', '', '', ''),
	(6, 1, 4, 0, 'DISABLED-DEVICE', '192.0.2.6', '', 'on', '')");
$db->exec("INSERT INTO user_auth (id, username, password, realm, full_name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
	(5, 'viewer', '', 0, 'Viewer', 'on', 2, 2, 2, 2),
	(6, 'grouped', '', 0, 'Grouped', 'on', 2, 2, 2, 2)");
$db->exec("INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (5, 3, 3)");
$db->exec("INSERT INTO user_auth_group (id, name, description, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES (1, 'devices', 'devices', 'on', 2, 2, 2, 2)");
$db->exec("INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 6)");
$db->exec("INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (1, 4, 3)");

function as_user($user_id, callable $fn) {
	$_SESSION = array('sess_user_id' => $user_id);

	ob_start();
	$result = $fn();
	$output = ob_get_clean();

	return $result === null ? $output : $result;
}

/* the Location filter of graph_view.php, without and with a Site */
$viewer = as_user(5, function () {
	html_location_filter('', '', '');
});
check(strpos($viewer, 'SECRET-LOC-DC1') === false, 'A restricted user sees the location of a hidden device');
check(strpos($viewer, "<option value='ALLOWED-LOC'>ALLOWED-LOC</option>") !== false, 'A restricted user misses the location of an allowed device');
check(strpos($viewer, 'GROUP-LOC') === false, 'A restricted user sees the location of a device only another user may view');

$hidden_site = as_user(5, function () {
	html_location_filter('', '', 'WHERE site_id = ' . db_qstr('3'));
});
check(strpos($hidden_site, 'SECRET-LOC-DC1') === false, 'The Location filter of a hidden site names its locations');

$allowed_site = as_user(5, function () {
	html_location_filter('', '', 'WHERE site_id = ' . db_qstr('4'));
});
check(strpos($allowed_site, 'ALLOWED-LOC') !== false && strpos($allowed_site, 'GROUP-LOC') === false, 'The Location filter of an allowed site is wrong');

check(as_user(6, function () { return get_allowed_locations(); }) === array('GROUP-LOC'), 'Group permissions do not decide the locations');
check(as_user(1, function () { return get_allowed_locations(); }) === array('ALLOWED-LOC', 'GROUP-LOC', 'SECRET-LOC-DC1'), 'The administrator does not see every location');
check(as_user(1, function () { return get_allowed_locations('site_id = 3'); }) === array('SECRET-LOC-DC1'), 'A condition does not limit the locations');

/* the Site choices of a report item */
check(as_user(5, function () { return reports_item_sites(-1); }) === array(-1 => 'Any', 0 => 'None', 4 => 'ALLOWED-SITE'), 'A restricted user sees sites without an allowed device in a report item');
check(as_user(5, function () { return reports_item_sites(3); }) === array(-1 => 'Any', 0 => 'None', 4 => 'ALLOWED-SITE', 3 => 'Restricted'), 'A saved hidden site is named in a report item');
check(as_user(6, function () { return reports_item_sites(0); }) === array(-1 => 'Any', 0 => 'None', 4 => 'ALLOWED-SITE'), 'Group permissions do not decide the report item sites');
check(as_user(1, function () { return reports_item_sites(0); }) === array(-1 => 'Any', 0 => 'None', 4 => 'ALLOWED-SITE', 5 => 'EMPTY-SITE', 3 => 'SECRET-SITE-PROD'), 'The administrator does not see every site in a report item');

/* the device a console page header names, here for an administrator who hides disabled devices */
$db->exec("INSERT INTO settings_user (user_id, name, value) VALUES (1, 'hide_disabled', 'on'), (5, 'hide_disabled', 'on')");

check(as_user(5, function () { return get_allowed_device_description(3); }) === 'ALLOWED-DEVICE', 'A restricted user misses the name of an allowed device');
check(as_user(5, function () { return get_allowed_device_description(2); }) === 'Restricted', 'A restricted user sees the name of a hidden device');
check(as_user(5, function () { return get_allowed_device_description(99); }) === 'Restricted', 'A restricted user sees something other than Restricted for a missing device');
check(as_user(1, function () { return get_allowed_device_description(6); }) === 'DISABLED-DEVICE', 'The administrator does not see the name of a disabled device');
check(as_user(1, function () { return get_allowed_device_description(2, 'CONCAT(description, " ( ", hostname, " )")'); }) === 'SECRET-DEVICE-TWO ( 192.0.2.2 )', 'The administrator does not see the device and its hostname');
check(as_user(1, function () { return get_allowed_device_description(99); }) === false, 'The administrator sees a name for a missing device');

/* the Site filter, already limited, stays so */
$sites = as_user(5, function () {
	html_site_filter('-1');
});
check(strpos($sites, 'SECRET-SITE-PROD') === false && strpos($sites, 'ALLOWED-SITE') !== false, 'The Site filter is wrong for a restricted user');

print json_encode(array('passed' => $passed));
