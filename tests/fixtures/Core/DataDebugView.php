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

namespace Cacti\Test\DataDebugView;

use PDO;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * Renders the Data Source Troubleshooter view (debug_view() in data_debug.php)
 * and exercises dsdebug_poller_bottom() in lib/dsdebug.php against an in-memory
 * SQLite database. The production functions are loaded unchanged with their
 * original line numbers.
 */

$root = dirname(__DIR__, 3);

$GLOBALS['config'] = array(
	'rra_path'        => '/var/lib/cacti/rra',
	'cacti_server_os' => 'unix'
);
$GLOBALS['passed'] = 0;
$GLOBALS['cells']  = array();
$GLOBALS['boxes']  = array();
$GLOBALS['status'] = 'complete';
$GLOBALS['title']  = 'Router - Traffic';
$GLOBALS['rrd_path'] = '';

class CactiSecureHeaders {
	public static function getNonceAttribute() : string {
		return '';
	}
}

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->exec('CREATE TABLE data_debug (id INTEGER PRIMARY KEY, started INTEGER, done INTEGER, user INTEGER, datasource INTEGER, info TEXT, issue TEXT)');
$db->exec('CREATE TABLE data_template_data (local_data_id INTEGER PRIMARY KEY, data_source_path TEXT, active TEXT, rrd_step INTEGER)');
$GLOBALS['db'] = $db;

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

function cacti_unserialize($value) {
	if (!is_string($value) || $value === '') {
		return array();
	}

	return unserialize($value, array('allowed_classes' => false));
}

function get_filter_request_var(string $name) {
	return isset($_REQUEST[$name]) ? (int) $_REQUEST[$name] : 0;
}

function read_config_option(string $name) : string {
	if ($name === 'path_rrdtool') {
		return '/usr/bin/rrdtool';
	}

	return '';
}

function db_table_exists(string $table) : bool {
	$stmt = $GLOBALS['db']->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?");
	$stmt->execute(array($table));

	return $stmt->fetchColumn() !== false;
}

function db_fetch_assoc(string $sql) : array {
	return $GLOBALS['db']->query($sql)->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_row_prepared(string $sql, array $params = array()) : array {
	$stmt = $GLOBALS['db']->prepare($sql);
	$stmt->execute(array_values($params));
	$row = $stmt->fetch(PDO::FETCH_ASSOC);

	return is_array($row) ? $row : array();
}

function db_execute_prepared(string $sql, array $params = array()) : bool {
	$stmt = $GLOBALS['db']->prepare($sql);

	return $stmt->execute(array_values($params));
}

function set_error_handler($callback) {
	if (is_string($callback) && function_exists(__NAMESPACE__ . '\\' . $callback)) {
		$callback = __NAMESPACE__ . '\\' . $callback;
	}

	return \set_error_handler($callback);
}

function dsdebug_error_handler($errno, $errmsg, $filename, $linenum, $vars = array()) : bool {
	return false;
}

function debug_icon($result) : string {
	return '[icon:' . (is_scalar($result) ? (string) $result : 'arr') . ']';
}

function debug_icon_valid_result($result) : string {
	return '[valid]';
}

function debug_process_status($id) : string {
	return $GLOBALS['status'];
}

function get_data_source_title($id) : string {
	return $GLOBALS['title'];
}

function get_data_source_path($id, bool $expand) : string {
	if ($GLOBALS['rrd_path'] !== '') {
		return $GLOBALS['rrd_path'];
	}

	return '/nonexistent/' . $id . '.rrd';
}

function is_resource_writable(string $path) : bool {
	return is_writable($path);
}

function get_running_user() : string {
	return 'poller';
}

function rrdtool_function_info($id) : array {
	return array('last_update' => 2000);
}

function rrdtool_cacti_compare($id, array $rrdinfo) : array {
	return array();
}

function log_dsdebug_statistics(string $type, int $checks, int $issues) : void {
}

function cacti_log(string $message, bool $output = false, string $environ = 'SYSTEM') : void {
}

function html_start_box(string $title) : void {
	$GLOBALS['boxes'][] = $title;
}

function html_header(array $columns) : void {
}

function html_end_box() : void {
}

function form_alternate_row() : void {
}

function form_end_row() : void {
}

/* form_selectable_cell() prints its value as HTML, form_selectable_ecell() escapes it first. */
function form_selectable_cell($value, $id, string $width = '', string $style = '', string $title = '') : void {
	$GLOBALS['cells'][] = array('html' => (string) $value, 'title' => $title);
}

function form_selectable_ecell($value, $id, string $width = '', string $style = '', string $title = '') : void {
	$GLOBALS['cells'][] = array('html' => html_escape((string) $value), 'title' => $title);
}

function check(bool $condition, string $label) : void {
	if (!$condition) {
		throw new RuntimeException('Failed: ' . $label);
	}

	$GLOBALS['passed']++;
}

\cacti_fixture_source_function($root . '/data_debug.php', 'debug_view', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/dsdebug.php', 'dsdebug_format_value', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/dsdebug.php', 'dsdebug_repair_status', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/dsdebug.php', 'dsdebug_poller_bottom', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/html.php', 'html_escape', __NAMESPACE__);

function seed_check(int $id, array $check, string $data_source_path = '<path_rra>/router_traffic_in_12.rrd') : void {
	$db = $GLOBALS['db'];

	$db->prepare('DELETE FROM data_debug WHERE datasource = ?')->execute(array($id));
	$db->prepare('DELETE FROM data_template_data WHERE local_data_id = ?')->execute(array($id));

	$stmt = $db->prepare('INSERT INTO data_debug (id, started, done, user, datasource, info, issue) VALUES (?, ?, ?, ?, ?, ?, ?)');
	$stmt->execute(array(
		isset($check['id']) ? (int) $check['id'] : $id,
		isset($check['started']) ? (int) $check['started'] : time(),
		isset($check['done']) ? (int) $check['done'] : 0,
		1,
		$id,
		isset($check['info']) ? $check['info'] : serialize(array()),
		isset($check['issue']) ? $check['issue'] : ''
	));

	$stmt = $db->prepare('INSERT INTO data_template_data (local_data_id, data_source_path, active, rrd_step) VALUES (?, ?, ?, ?)');
	$stmt->execute(array($id, $data_source_path, 'on', 300));
}

function view_datasource(int $id, string $status, string $title = 'Router - Traffic') : array {
	$_REQUEST          = array('id' => (string) $id);
	$GLOBALS['cells']  = array();
	$GLOBALS['boxes']  = array();
	$GLOBALS['status'] = $status;
	$GLOBALS['title']  = $title;

	ob_start();
	debug_view();
	ob_end_clean();

	$values = array();

	for ($i = 0; $i + 2 < cacti_sizeof($GLOBALS['cells']); $i += 3) {
		$values[$GLOBALS['cells'][$i]['html']] = array(
			'html'  => $GLOBALS['cells'][$i + 1]['html'],
			'title' => $GLOBALS['cells'][$i + 1]['title'],
			'icon'  => $GLOBALS['cells'][$i + 2]['html']
		);
	}

	$values['repair'] = end($GLOBALS['cells']);

	return $values;
}

/* 1. Finished check: poller results one per line, each value escaped once, placeholder visible. */
seed_check(12, array(
	'done'  => 1,
	'issue' => '',
	'info'  => serialize(array(
		'last_result' => array('traffic_in' => '10', 'traffic_out' => '<b>&20'),
		'rrd_exists'  => '1',
		'active'      => 'on',
		'rrd_match'   => 1
	))
));

$values = view_datasource(12, 'complete', 'Router <b>&amp; Traffic');

$poller = $values['Did the poller receive valid data?'];
check($poller['html'] === "traffic_in = 10<br>\ntraffic_out = &lt;b&gt;&amp;20", 'poller results shown one per line');
check($poller['title'] === $poller['html'], 'poller results tooltip matches the cell');
check(strpos($poller['html'], '&lt;br&gt;') === false, 'line breaks are tags, not escaped text');
check(strpos($poller['html'], '&amp;amp;') === false, 'entities are not double-escaped');

$path = $values['Is RRDfile writeable by poller?'];
check($path['html'] === '/var/lib/cacti/rra/router_traffic_in_12.rrd', 'RRDfile path shown once escaped');
check($values['Is RRA Folder writeable by poller?']['html'] === '/var/lib/cacti/rra', 'RRA folder taken from expanded path');

$title = $values['Were we able to convert the title?'];
check($title['html'] === 'Router &lt;b&gt;&amp; Traffic', 'data source title escaped once, not twice');

check($values['RRDfile Owner']['html'] === '&lt;not set&gt;', 'unset placeholder text is escaped and visible');
check($values['Does the RRDfile Exist?']['html'] === 'Yes', 'RRDfile existence shown');
check($values['Issues']['html'] === '', 'no issue for a clean check');
check($values['repair']['html'] === 'No Repair Recommendations', 'finished check stops waiting for repairs');
check(strpos($GLOBALS['boxes'][0], 'Data Source Troubleshooter [ Analysis Complete!') === 0, 'finished check offers a rerun');

/* 2. Running check with a long value shortened before escaping. */
seed_check(13, array(
	'done'  => 0,
	'issue' => '',
	'info'  => serialize(array(
		'last_result' => array('in' => str_repeat('a', 94) . '&bc')
	))
));

$values = view_datasource(13, 'waiting');

$poller = $values['Did the poller receive valid data?'];
check($poller['html'] === 'in = ' . str_repeat('a', 94) . '&amp;', 'long value shortened before escaping');
check($poller['title'] === 'in = ' . str_repeat('a', 94) . '&amp;bc', 'tooltip keeps the whole value');
check($values['repair']['html'] === 'Waiting on Data Source Check to Complete', 'running check still waits for repairs');
check($values['Issues']['html'] === 'Waiting on analysis and RRDfile update', 'running check reports it is waiting');

/* 3. dsdebug_poller_bottom() finishes a clean check with empty issue string in SQLite, then debug_view() renders it. */
$tmpDir = sys_get_temp_dir() . '/cacti-dsdebug-probe-' . getmypid();
mkdir($tmpDir, 0700, true);
$tmpRrd = $tmpDir . '/router_traffic_in_14.rrd';
file_put_contents($tmpRrd, 'rrd');

try {
	$GLOBALS['config']['rra_path'] = $tmpDir;
	$GLOBALS['rrd_path']           = $tmpRrd;

	seed_check(14, array(
		'started' => time(),
		'done'    => 0,
		'issue'   => '',
		'info'    => serialize(array(
			'rrd_folder_writable' => '',
			'rrd_writable'        => '',
			'rrd_exists'          => '',
			'active'              => '',
			'owner'               => '',
			'runas_website'       => 'www-data',
			'runas_poller'        => '',
			'last_result'         => array('traffic_in' => '42', 'traffic_out' => '84'),
			'valid_data'          => '',
			'rra_timestamp'       => 1000,
			'rra_timestamp2'      => '',
			'convert_name'        => '',
			'rrd_match'           => ''
		))
	), '<path_rra>/router_traffic_in_14.rrd');

	$GLOBALS['db']->exec('DELETE FROM data_debug WHERE datasource <> 14');
	dsdebug_poller_bottom();

	$row = db_fetch_row_prepared('SELECT done, issue FROM data_debug WHERE datasource = ?', array(14));
	check((int) $row['done'] === 1, 'poller bottom marks clean check as done');
	check($row['issue'] === '', 'poller bottom leaves issue empty for clean check');

	$values = view_datasource(14, 'complete', 'Router - Clean');
	check($values['Issues']['html'] === '', 'view shows empty issues after poller bottom');
	check($values['Issues']['icon'] === '[icon:1]', 'view shows ok icon when issue is empty');
	check($values['repair']['html'] === 'No Repair Recommendations', 'view shows no repair recommendations after poller bottom');
} finally {
	if (file_exists($tmpRrd)) {
		unlink($tmpRrd);
	}

	if (is_dir($tmpDir)) {
		rmdir($tmpDir);
	}
}

print json_encode(array('passed' => $GLOBALS['passed']), JSON_THROW_ON_ERROR) . "\n";
