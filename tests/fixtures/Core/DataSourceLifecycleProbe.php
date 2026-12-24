<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real data source lifecycle code (delete with graph items, change
 * data template, add a data template item, single output item mapping)
 * against a disposable MariaDB database and prints what changed as JSON.
 *
 *   php DataSourceLifecycleProbe.php <delete_graph_items|change_template|rrd_add|single_output|change_host>
 *
 * See tests/Helpers/LifecycleDatabase.php for the database settings. Without a
 * database server the probe reports that it was skipped.
 */

if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 3);

require $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/Helpers/LifecycleDatabase.php';

if (!lifecycle_db_available()) {
	print json_encode(['skipped' => true]);

	exit(0);
}

require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

$config           = ['is_web' => false];
$ds_actions       = [];
$struct_data_source = [];
$struct_data_source_item = array_fill_keys(['data_source_name', 'rrd_minimum', 'rrd_maximum', 'data_source_type_id', 'rrd_heartbeat', 'data_input_field_id'], []);
$GLOBALS['calls']   = [];
$GLOBALS['logged']  = [];
$GLOBALS['request'] = [];

final class ProbeActionDone extends Exception {
}

function cacti_log($message, $output = false, $facility = 'CMDPHP', $level = '') {
	if (strpos($message, 'DEVEL: ') !== 0) {
		$GLOBALS['logged'][] = $message;
	}
}
function read_config_option($name, $force = false) {
	return '';
}
function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('Unexpected SQL failure: ' . implode(' | ', $GLOBALS['logged']));
}
function csrf_require_post() {
}
function isset_request_var($name) {
	return isset($GLOBALS['request'][$name]);
}
function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}
function get_nfilter_request_var($name) {
	return get_request_var($name);
}
function get_filter_request_var($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return get_request_var($name);
}
function set_request_var($name, $value) {
	$GLOBALS['request'][$name] = $value;
}
function sanitize_unserialize_selected_items($items) {
	return $items;
}
function api_plugin_hook_function($name, $data = '') {
	if ($name == 'data_source_action_bottom') {
		throw new ProbeActionDone();
	}

	return $data;
}
function snmpagent_data_source_action_bottom($data) {
}
function poller_push_to_remote_db_connect($id, $is_poller = false) {
	$GLOBALS['calls']['remote'][] = [$id, $is_poller];

	return $is_poller ? ($GLOBALS['remotes'][$id] ?? false) : false;
}
function remote_poller_up($poller_id) {
	return isset($GLOBALS['remotes'][$poller_id]);
}
function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['calls']['messages'][] = $id;
}

/* the data source actions check permissions since #10065; the probe user may change every data source */
function data_source_authorized($local_data_id) {
	return true;
}

function data_source_require_authorized($local_data_id, $host_id = 0) {
}
function __($text, ...$args) {
	return vsprintf($text, $args);
}
function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
	$GLOBALS['calls']['push_out_host'][] = [(int) $host_id, (int) $local_data_id];
}
function update_data_source_title_cache($local_data_id) {
}
function api_data_source_remove_multi($local_data_ids) {
	$GLOBALS['calls']['remove'][] = array_map('intval', $local_data_ids);
}
function get_hash_data_template($id, $type = 'data_template') {
	return bin2hex(random_bytes(16));
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}


$pdo = lifecycle_db_open($root, [
	'host', 'data_local', 'data_template_data', 'data_template_rrd', 'data_input_data',
	'data_input_fields', 'data_source_profiles', 'graph_templates_item', 'poller_item', 'settings',
]);

$rows = function ($sql) use ($pdo) {
	return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
};

$scenario = $argv[1] ?? '';
$result   = [];

switch ($scenario) {
	case 'delete_graph_items':
		cacti_fixture_source_function($root . '/data_sources.php', 'form_actions', '');

		$pdo->exec("INSERT INTO host (id, poller_id, description, hostname) VALUES (1, 1, 'main', '192.0.2.1'), (2, 2, 'remote', '192.0.2.2')");
		$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (30, 1, 2), (31, 1, 1)');
		$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES (100, 30, 1, 'a'), (101, 31, 1, 'b'), (102, 32, 1, 'c')");
		$pdo->exec('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id) VALUES (20, 5, 100), (20, 5, 101), (20, 5, 102), (0, 5, 100)');

		$GLOBALS['request'] = ['selected_items' => [30, 31], 'drp_action' => '1', 'delete_type' => '2'];

		try {
			form_actions();
		} catch (ProbeActionDone $e) {
		}

		$result['calls'] = $GLOBALS['calls'];
		$result['items'] = $rows('SELECT local_graph_id, task_item_id FROM graph_templates_item ORDER BY local_graph_id, task_item_id');

		break;
	case 'change_template':
		cacti_fixture_source_function($root . '/lib/template.php', 'change_data_template', '');
		cacti_fixture_source_function($root . '/lib/template.php', 'data_input_field_always_checked', '');

		// Template 318 and its copy 433; the copy has a fixed minimum of 1, an overridable maximum
		// and a one-minute heartbeat, while the data source keeps its own ten-minute profile.
		$pdo->exec("INSERT INTO data_source_profiles (id, hash, name, step, heartbeat) VALUES (4, 'p4', 'ten minutes', 600, 1200)");
		$pdo->exec("INSERT INTO data_template_data (id, local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, data_source_profile_id) VALUES (1, 0, 0, 318, 2, 'generic', 1), (2, 0, 0, 433, 2, 'copy', 1), (3, 1, 1439, 318, 2, 'probe', 4)");
		$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (1439, 318, 1)');
		$pdo->exec("INSERT INTO data_template_rrd (id, local_data_template_rrd_id, local_data_id, data_template_id, t_rrd_maximum, rrd_maximum, rrd_minimum, rrd_heartbeat, data_source_type_id, data_source_name) VALUES
			(626, 0, 0, 318, 'on', 'U', 0, 600, 1, 'snmp_oid'),
			(2481, 0, 0, 433, 'on', 'U', 1, 120, 1, 'snmp_oid'),
			(2473, 626, 1439, 318, '', '100', 0, 1200, 1, 'snmp_oid'),
			(2474, 999, 1439, 318, '', 'U', 0, 600, 1, 'legacy')");

		change_data_template(1439, 433);

		$items = function () use ($rows) {
			return $rows('SELECT id, local_data_template_rrd_id, data_template_id, rrd_maximum, rrd_minimum, rrd_heartbeat FROM data_template_rrd WHERE local_data_id = 1439 ORDER BY id');
		};

		$result['changed'] = $items();

		// Saving the data source again with the same template keeps its own values.
		$pdo->exec('UPDATE data_template_rrd SET rrd_minimum = 5 WHERE id = 2473');
		change_data_template(1439, 433);
		$result['saved_again'] = $items();

		break;
	case 'rrd_add':
		cacti_fixture_source_function($root . '/data_templates.php', 'template_rrd_add', '');

		$pdo->exec("INSERT INTO data_source_profiles (id, hash, name, step, heartbeat) VALUES (2, 'p2', 'template', 300, 1200), (3, 'p3', 'fast', 60, 120)");
		$pdo->exec("INSERT INTO data_template_data (local_data_template_data_id, local_data_id, data_template_id, data_input_id, name, data_source_profile_id) VALUES (0, 0, 433, 2, 'copy', 2), (1, 1439, 433, 2, 'one', 3), (1, 1440, 433, 2, 'two', 0)");
		$pdo->exec("INSERT INTO data_template_rrd (local_data_template_rrd_id, local_data_id, data_template_id, rrd_maximum, data_source_name) VALUES (0, 0, 433, 'U', 'ds')");

		$GLOBALS['request'] = ['id' => 433];

		template_rrd_add();
		template_rrd_add();

		$result['items'] = $rows("SELECT local_data_id, data_source_name, rrd_maximum, rrd_minimum, rrd_heartbeat FROM data_template_rrd WHERE data_source_name != 'ds' ORDER BY data_source_name, local_data_id");

		break;
	case 'single_output':
		cacti_fixture_source_function($root . '/lib/utility.php', 'get_single_output_data_source_item_id', '');

		// The template gained an item 'ds' after 'snmp_oid' was graphed.
		$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES (2473, 1439, 433, 'snmp_oid'), (2490, 1439, 433, 'ds'), (2500, 1440, 433, 'snmp_oid'), (2501, 1440, 433, 'ds')");
		$pdo->exec('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id) VALUES (866, 5, 2473)');

		$result['graphed']   = (int) get_single_output_data_source_item_id(1439);
		$result['ungraphed'] = (int) get_single_output_data_source_item_id(1440);
		$result['missing']   = get_single_output_data_source_item_id(1449);

		// The poller writes 'snmp_oid' to an ungraphed data source, then only the new 'ds_1' is graphed.
		$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES (2510, 1441, 433, 'snmp_oid'), (2511, 1441, 433, 'ds_1')");
		$pdo->exec('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id) VALUES (867, 5, 2511)');
		$pdo->exec("INSERT INTO poller_item (local_data_id, rrd_name, rrd_path, arg1) VALUES (1441, 'snmp_oid', '/rra/probe_1441.rrd', '.1.3.6.1.2.1.1.3.0')");

		$result['mapped'] = (int) get_single_output_data_source_item_id(1441);

		break;
	case 'change_host':
		cacti_fixture_source_function($root . '/lib/api_data_source.php', 'api_data_source_change_host', '');
		cacti_fixture_source_function($root . '/lib/api_data_source.php', 'api_data_source_purge_from_remote', '');
		cacti_fixture_source_function($root . '/lib/api_data_source.php', 'api_data_source_cache_crc_update', '');

		// Collector 2 is up and still holds the moved data source; collector 3 is down.
		$remote = 'cacti_lifecycle_remote_' . bin2hex(random_bytes(6));
		$pdo->exec("CREATE DATABASE `$remote`"); // NOSONAR: the name is generated above from random_bytes(), not input
		register_shutdown_function(static function () use ($pdo, $remote) : void {
			$pdo->exec("DROP DATABASE IF EXISTS `$remote`"); // NOSONAR: the name is generated above from random_bytes(), not input
		});
		$pdo->exec("CREATE TABLE `$remote`.poller_item LIKE poller_item");
		$pdo->exec("CREATE TABLE `$remote`.data_local LIKE data_local");
		$pdo->exec("INSERT INTO `$remote`.data_local (id, data_template_id, host_id) VALUES (30, 1, 2), (33, 1, 2)");
		$pdo->exec("INSERT INTO `$remote`.poller_item (local_data_id, rrd_name, host_id, poller_id) VALUES (30, 'a', 2, 2), (33, 'd', 2, 2)");

		$remote_pdo = new PDO($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) . ':host=' . lifecycle_db_env('HOST') . ';port=' . (lifecycle_db_env('PORT') ?: '3306') . ';dbname=' . $remote . ';charset=utf8mb4', lifecycle_db_env('USER') ?: 'root', lifecycle_db_env('PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
		$GLOBALS['remotes'] = [2 => $remote_pdo, 4 => false];

		$pdo->exec("INSERT INTO host (id, poller_id, description, hostname) VALUES (1, 1, 'main', '192.0.2.1'), (2, 2, 'old', '192.0.2.2'), (3, 3, 'down', '192.0.2.3'), (4, 4, 'new', '192.0.2.4')");
		$pdo->exec('INSERT INTO data_local (id, data_template_id, host_id) VALUES (30, 1, 2), (31, 1, 3), (32, 1, 1), (33, 1, 2)');

		api_data_source_change_host([30, 31, 32], 4);

		$result['host_ids']        = array_map('intval', array_column($rows('SELECT host_id FROM data_local WHERE id IN (30, 31, 32) ORDER BY id'), 'host_id'));
		$result['remote_items']    = array_map('intval', array_column($remote_pdo->query('SELECT local_data_id FROM poller_item ORDER BY local_data_id')->fetchAll(PDO::FETCH_ASSOC), 'local_data_id'));
		$result['remote_sources']  = array_map('intval', array_column($remote_pdo->query('SELECT id FROM data_local ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'id'));
		$result['crc']             = array_column($rows("SELECT name FROM settings WHERE name LIKE 'poller_replicate_data_source_cache_crc_%' ORDER BY name"), 'name');
		$result['messages']        = $GLOBALS['calls']['messages'] ?? [];
		$result['push_out_host']   = $GLOBALS['calls']['push_out_host'];

		break;
	default:
		fwrite(STDERR, "unknown scenario '$scenario'\n");

		exit(1);
}

print json_encode($result);
