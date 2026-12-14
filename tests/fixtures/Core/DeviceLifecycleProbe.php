<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Runs the real device data query code (Sync to Device Template, the device
 * page re-index method change) against a disposable MariaDB database and
 * prints what changed as JSON.
 *
 *   php DeviceLifecycleProbe.php <sync_template|query_change|reload_query>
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
$GLOBALS['calls']   = [];
$GLOBALS['logged']  = [];
$GLOBALS['request'] = [];
$GLOBALS['dq_results'] = [];

set_error_handler(static function ($errno, $message, $file, $line) {
	throw new ErrorException($message, 0, $errno, $file, $line);
});

function cacti_log($message, $output = false, $facility = 'CMDPHP', $level = '') {
	if (strpos($message, 'DEVEL: ') !== 0) {
		$GLOBALS['logged'][] = $message;
	}
}
function read_config_option($name, $force = false) {
	return $name == 'reindex_method' ? '1' : '';
}
function cacti_debug_backtrace($message, $output = false, $log = true, $level = 0, $skip = 0) {
	throw new RuntimeException('Unexpected SQL failure: ' . implode(' | ', $GLOBALS['logged']));
}
function __($text, ...$args) {
	return vsprintf($text, $args);
}
function raise_message($id, $text = '', $level = 0) {
	$GLOBALS['calls']['messages'][] = $id;
}
function remote_poller_up($poller_id) {
	return true;
}
function poller_push_to_remote_db_connect($device_or_poller, $is_poller = false) {
	// the remote collector answers the first connection only
	return array_shift($GLOBALS['remote']);
}
function run_data_query($host_id, $snmp_query_id) {
	$GLOBALS['calls']['run_data_query'][] = (int) $snmp_query_id;

	return array_shift($GLOBALS['dq_results']);
}
function automation_hook_graph_template($host_id, $graph_template_id) {
}
function api_plugin_hook_function($name, $data = '') {
	return $data;
}
function get_filter_request_var($name) {
	return get_request_var($name);
}
function get_request_var($name) {
	return $GLOBALS['request'][$name] ?? '';
}
function api_device_dq_change($device_id, $data_query_id, $reindex_method) {
	$GLOBALS['calls']['dq_change'][] = [(int) $device_id, (int) $data_query_id, (int) $reindex_method];
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

$pdo = lifecycle_db_open($root, [
	'host', 'host_snmp_query', 'host_snmp_cache', 'host_template_snmp_query', 'host_template_graph',
	'host_graph', 'graph_templates', 'graph_local', 'snmp_query_graph',
]);

$rows = function ($sql) use ($pdo) {
	return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
};

$scenario = $argv[1] ?? '';
$result   = [];

switch ($scenario) {
	case 'sync_template':
		cacti_fixture_source_function($root . '/lib/api_device.php', 'api_device_update_host_template', '');

		$pdo->exec("INSERT INTO host (id, poller_id, host_template_id, description, hostname) VALUES (82, 2, 7, 'r3l_local1', '127.0.0.1')");
		$pdo->exec('INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (7, 16), (7, 70), (7, 71)');
		$pdo->exec('INSERT INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (82, 16, 0), (82, 70, 0)');
		$pdo->exec("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (82, 16, 'ifIndex', '1', '1', '.1')");

		$GLOBALS['remote'] = [$pdo, false];

		api_device_update_host_template(82, 7);

		$result['reindex'] = array_map('intval', array_column($rows('SELECT snmp_query_id, reindex_method FROM host_snmp_query WHERE host_id = 82 ORDER BY snmp_query_id'), 'reindex_method', 'snmp_query_id'));
		$result['calls']   = $GLOBALS['calls'];

		break;
	case 'query_change':
		cacti_fixture_source_function($root . '/host.php', 'host_change_query', '');

		$pdo->exec('INSERT INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (82, 16, 1)');

		foreach ([['host_id' => 82, 'reindex_method' => 0], ['host_id' => 82, 'data_query_id' => 99, 'reindex_method' => 0], ['host_id' => 82, 'data_query_id' => 16, 'reindex_method' => 0]] as $request) {
			$GLOBALS['request'] = $request;

			host_change_query();
		}

		$result['calls'] = $GLOBALS['calls'];

		break;
	case 'reload_query':
		cacti_fixture_source_function($root . '/host.php', 'host_reload_query', '');

		$_SESSION              = [];
		$GLOBALS['request']    = ['host_id' => 82, 'id' => 16];
		$GLOBALS['dq_results'] = [false, null, true];

		host_reload_query();
		$result['failed'] = $_SESSION['sess_dq_failed'] ?? [];

		host_reload_query();
		$result['empty'] = $_SESSION['sess_dq_failed'][82] ?? [];

		$_SESSION['sess_dq_failed'][82][16] = true;
		host_reload_query();
		$result['recovered'] = $_SESSION['sess_dq_failed'][82] ?? [];

		break;
	default:
		fwrite(STDERR, "unknown scenario '$scenario'\n");

		exit(1);
}

print json_encode($result);
