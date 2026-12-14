<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real graph lifecycle functions (duplicate, change device, convert
 * to graph template, change graph template) against a disposable MariaDB
 * database and prints what they changed as JSON.
 *
 *   php GraphLifecycleProbe.php <duplicate|change_device|to_template|retemplate>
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

$config             = ['is_web' => false];
$struct_graph       = [];
$struct_graph_item  = [];
$GLOBALS['calls']   = [];
$GLOBALS['logged']  = [];

function cacti_log($message, $output = false, $facility = 'CMDPHP', $level = '') {
	if (strpos($message, 'DEVEL: ') !== 0) {
		$GLOBALS['logged'][] = ['message' => $message, 'level' => $level];
	}
}
function read_config_option($name, $force = false) {
	return '';
}
function set_config_option($name, $value) {
}
function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('Unexpected SQL failure: ' . json_encode($GLOBALS['logged']));
}
function api_plugin_hook_function($name, $data = '') {
	return $data;
}
function get_hash_graph_template($id, $type = 'graph_template') {
	return bin2hex(random_bytes(16));
}
function update_graph_title_cache($local_graph_id) {
	$GLOBALS['calls']['title'][] = (int) $local_graph_id;
}
function api_data_source_change_host($data_sources, $device_id) {
	$GLOBALS['calls']['change_host'][] = [array_map('intval', $data_sources), (int) $device_id];
}
function api_aggregate_disassociate($local_graph_id, $graphs) {
	$GLOBALS['calls']['disassociate'][] = [(int) $local_graph_id, $graphs];
}
function update_graph_data_source_output_type($local_graph_id, $output_type_id) {
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

foreach (['api_duplicate_graph', 'api_graph_change_device', 'api_graph_remove_aggregate_items'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_graph.php', $function, '');
}

foreach (['parse_graph_template_id', 'resequence_graphs', 'change_graph_template', 'graph_to_graph_template'] as $function) {
	cacti_fixture_source_function($root . '/lib/template.php', $function, '');
}

$pdo = lifecycle_db_open($root, [
	'graph_local', 'graph_templates', 'graph_templates_graph', 'graph_templates_item',
	'graph_tree_items', 'data_template_rrd', 'host_snmp_query', 'aggregate_graphs',
	'aggregate_graphs_items', 'reports_items',
]);

$rows = function ($sql) use ($pdo) {
	return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
};

$scenario = $argv[1] ?? '';
$result   = [];

switch ($scenario) {
	case 'duplicate':
		$pdo->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index) VALUES (10, 5, 1, 16, 36, '1')");
		$pdo->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title, title_cache) VALUES (10, 5, '|host_description| - Traffic', 'probe - Traffic')");

		$copy = api_duplicate_graph(10, 0, '<graph_title> (1)');

		$result['copy'] = $rows("SELECT graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index FROM graph_local WHERE id = $copy")[0];

		break;
	case 'change_device':
		$pdo->exec("INSERT INTO graph_local (id, graph_template_id, host_id, snmp_query_id, snmp_query_graph_id, snmp_index) VALUES (20, 5, 1, 16, 36, '2')");
		$pdo->exec('INSERT INTO host_snmp_query (host_id, snmp_query_id) VALUES (2, 16)');
		$pdo->exec("INSERT INTO data_template_rrd (id, local_data_id, data_template_id, data_source_name) VALUES (100, 30, 1, 'traffic_in'), (101, 30, 1, 'traffic_out'), (102, 31, 1, 'errors')");
		$pdo->exec('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id) VALUES (20, 5, 100), (20, 5, 101), (20, 5, 102), (20, 5, 0)');

		$result['missing_query'] = api_graph_change_device(20, 3);
		$result['calls_after_missing'] = $GLOBALS['calls'];
		$result['moved'] = api_graph_change_device(20, 2);
		$result['calls'] = $GLOBALS['calls'];
		$result['host_id'] = (int) $rows('SELECT host_id FROM graph_local WHERE id = 20')[0]['host_id'];

		break;
	case 'to_template':
		$pdo->exec("INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (40, 0, 1)");
		$pdo->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title) VALUES (40, 0, 'probe graph')");
		$pdo->exec('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id) VALUES (40, 0, 100)');
		$pdo->exec("INSERT INTO aggregate_graphs (id, aggregate_template_id, local_graph_id, title_format, graph_template_id, gprint_prefix, graph_type, total, total_type, total_prefix, order_type, user_id) VALUES (1, 1, 854, 'aggregate', 5, '', 0, 0, 0, '', 0, 1)");
		$pdo->exec('INSERT INTO aggregate_graphs_items (aggregate_graph_id, local_graph_id, sequence) VALUES (1, 40, 1)');
		$pdo->exec("INSERT INTO reports_items (report_id, local_graph_id, item_text) VALUES (1, 40, ''), (1, 41, '')");

		graph_to_graph_template(40, '<graph_title> Template');

		$result['calls']         = $GLOBALS['calls'];
		$result['reports_items'] = array_map('intval', array_column($rows('SELECT local_graph_id FROM reports_items ORDER BY local_graph_id'), 'local_graph_id'));
		$result['graph_local']   = count($rows('SELECT id FROM graph_local WHERE id = 40'));

		break;
	case 'retemplate':
		// Template 5 has two items, template 6 has three, graph 50 uses template 5.
		$pdo->exec("INSERT INTO graph_templates_graph (id, local_graph_template_graph_id, local_graph_id, graph_template_id, title) VALUES (1, 0, 0, 5, 'five'), (2, 0, 0, 6, 'six'), (3, 1, 50, 5, 'graph')");
		$pdo->exec('INSERT INTO graph_templates_item (id, local_graph_id, graph_template_id, sequence) VALUES (1, 0, 5, 1), (2, 0, 5, 2), (3, 0, 6, 1), (4, 0, 6, 2), (5, 0, 6, 3)');
		$pdo->exec('INSERT INTO graph_templates_item (id, local_graph_id, graph_template_id, local_graph_template_item_id, sequence) VALUES (10, 50, 5, 1, 1), (11, 50, 5, 2, 2)');
		$pdo->exec('INSERT INTO graph_local (id, graph_template_id, host_id) VALUES (50, 5, 1)');

		change_graph_template(50, 6, true);

		$result['changed'] = $GLOBALS['logged'];
		$result['items']   = array_map('intval', array_column($rows('SELECT local_graph_template_item_id FROM graph_templates_item WHERE local_graph_id = 50 ORDER BY sequence'), 'local_graph_template_item_id'));

		// A graph of the same template with a duplicated item still needs repair.
		$pdo->exec('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, local_graph_template_item_id, sequence) VALUES (50, 6, 3, 9)');
		$GLOBALS['logged'] = [];

		change_graph_template(50, 6, true);

		$result['repaired'] = $GLOBALS['logged'];
		$result['repaired_items'] = count($rows('SELECT id FROM graph_templates_item WHERE local_graph_id = 50'));

		break;
	default:
		fwrite(STDERR, "unknown scenario '$scenario'\n");

		exit(1);
}

print json_encode($result);
