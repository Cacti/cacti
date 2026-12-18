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
 * Runs the Graph Template compatibility helpers against a SQLite copy of the
 * tables they read, the Spike Kill statistics output for an all NaN archive,
 * the paging separator and the Data Source Profile and LDAP domain saves, and
 * prints what each did as JSON.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 3);

define('MESSAGE_LEVEL_ERROR', 3);
define('MESSAGE_LEVEL_WARN', 2);

$GLOBALS['probe_req']     = array();
$GLOBALS['probe_error']   = false;
$GLOBALS['probe_calls']   = array();
$GLOBALS['probe_session'] = array();

function cacti_log($message, $output = false, $facility = '', $level = 0) {
}

function cacti_sizeof($value) {
	return is_array($value) ? count($value) : 0;
}

function html_escape($value) {
	return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function __($text, ...$args) {
	return cacti_sizeof($args) ? vsprintf($text, $args) : $text;
}

function __esc($text, ...$args) {
	return html_escape(__($text, ...$args));
}

function number_format_i18n($number, $decimals = 0) {
	return number_format((float) $number, $decimals);
}

function read_config_option($name) {
	return '';
}

function array_rekey($array, $key, $key_value) {
	$out = array();

	foreach ($array as $row) {
		$out[$row[$key]] = is_array($key_value) ? array_intersect_key($row, array_flip($key_value)) : $row[$key_value];
	}

	return $out;
}

/* ---------- a SQLite stand-in for the database helpers ---------- */

function probe_db() {
	return $GLOBALS['probe_pdo'];
}

function probe_sql($sql) {
	/* SQLite 3.34 has no ordered GROUP_CONCAT, the fixture rows are inserted in order */
	return preg_replace('/GROUP_CONCAT\(([^()]*?)\s+ORDER BY[^)]*\)/i', 'GROUP_CONCAT($1)', $sql);
}

function db_qstr($value) {
	return probe_db()->quote((string) $value);
}

function db_fetch_assoc($sql) {
	return probe_db()->query(probe_sql($sql))->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_assoc_prepared($sql, $params = array()) {
	$statement = probe_db()->prepare(probe_sql($sql));
	$statement->execute($params);

	return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_cell_prepared($sql, $params = array()) {
	if (strpos($sql, 'data_source_profiles') !== false || strpos($sql, 'user_domains_ldap') !== false) {
		return '';
	}

	$statement = probe_db()->prepare(probe_sql($sql));
	$statement->execute($params);
	$value = $statement->fetchColumn();

	return $value === false ? '' : $value;
}

function db_execute($sql) {
	$GLOBALS['probe_calls'][] = 'db_execute:' . preg_replace('/\s+/', ' ', $sql);

	return true;
}

function db_execute_prepared($sql, $params = array()) {
	$GLOBALS['probe_calls'][] = 'db_execute_prepared:' . preg_replace('/\s+/', ' ', trim($sql));

	return true;
}

/* ---------- request, validation and message helpers ---------- */

function isset_request_var($name) {
	return array_key_exists($name, $GLOBALS['probe_req']);
}

function get_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function get_nfilter_request_var($name, $default = '') {
	return $GLOBALS['probe_req'][$name] ?? $default;
}

function set_request_var($name, $value) {
	$GLOBALS['probe_req'][$name] = $value;
}

function get_filter_request_var($name) {
	$GLOBALS['probe_calls'][] = 'validate:' . $name;

	if (isset($GLOBALS['probe_req'][$name]) && $GLOBALS['probe_req'][$name] !== '' && !is_numeric($GLOBALS['probe_req'][$name])) {
		throw new RuntimeException('validation error for ' . $name);
	}

	return $GLOBALS['probe_req'][$name] ?? '';
}

function form_input_validate($value, $name, $regexp, $allow_nulls, $message = 3) {
	if (($allow_nulls == false && $value == '') || ($regexp != '' && !preg_match('/' . $regexp . '/', (string) $value))) {
		$GLOBALS['probe_error'] = true;
	}

	return $value;
}

function is_error_message() {
	return $GLOBALS['probe_error'];
}

function raise_message($id, $message = '', $level = 0) {
	if ($id === 3 || $level == MESSAGE_LEVEL_ERROR) {
		$GLOBALS['probe_error'] = true;
	}

	$GLOBALS['probe_calls'][] = 'raise_message:' . $id;
}

function raise_message_html($id, $message = '', $level = 0) {
	raise_message($id, $message, $level);
}

function sql_save($save, $table, $key = 'id', $autoinc = true) {
	$GLOBALS['probe_calls'][] = 'sql_save:' . $table;

	return 7;
}

function csrf_require_post() {
}

function input_validate_input_number($value) {
}

function get_hash_data_source_profile($id) {
	return 'hash';
}

function form_secret_value($name, $current) {
	return $current;
}

function db_fetch_row_prepared($sql, $params = array()) {
	$rows = db_fetch_assoc_prepared($sql, $params);

	return cacti_sizeof($rows) ? $rows[0] : array();
}

function isempty_request_var($name) {
	return empty($GLOBALS['probe_req'][$name]);
}

function form_checkbox($name, ...$args) {
	$GLOBALS['probe_calls'][] = 'checkbox:' . $name;
}

function form_start($action, $id = '') {
}

function form_end($ajax = true) {
}

function html_start_box(...$args) {
}

function html_end_box(...$args) {
}

function form_hidden_box(...$args) {
}

function form_save_button(...$args) {
}

function cacti_header($url) {
	$GLOBALS['probe_calls'][] = 'cacti_header:' . $url;
}

function probe_reset(array $request) {
	$GLOBALS['probe_req']   = $request;
	$GLOBALS['probe_error'] = false;
	$GLOBALS['probe_calls'] = array();
	$_SESSION               = array();
}

/* ---------- security headers, sent before the probe prints anything ---------- */

require_once $root . '/lib/headers_secure.php';

CactiSecureHeaders::emitHeaders();

/* ---------- Graph Template compatibility ---------- */

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->sqliteCreateFunction('CONCAT_WS', function ($separator, ...$parts) {
	return implode($separator, $parts);
}, -1);
$GLOBALS['probe_pdo'] = $pdo;

$pdo->exec('CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)');
$pdo->exec('CREATE TABLE graph_templates_item (id INTEGER PRIMARY KEY AUTOINCREMENT, local_graph_id INTEGER, graph_template_id INTEGER, task_item_id INTEGER)');
$pdo->exec('CREATE TABLE data_template_rrd (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_template_id INTEGER, data_source_name TEXT)');
$pdo->exec('CREATE TABLE graph_local (id INTEGER PRIMARY KEY, snmp_query_id INTEGER, graph_template_id INTEGER)');
$pdo->exec('CREATE TABLE snmp_query_graph (id INTEGER PRIMARY KEY, snmp_query_id INTEGER, graph_template_id INTEGER, name TEXT)');
$pdo->exec('CREATE TABLE snmp_query_graph_rrd (snmp_query_graph_id INTEGER, snmp_field_name TEXT)');

$pdo->exec("INSERT INTO graph_templates VALUES (1,'Traffic'),(2,'Traffic In'),(3,'Processes'),(4,'Traffic and Processes'),(5,'Traffic Upper Case'),(6,'Traffic Blank Name'),(7,'Value A'),(8,'Value A and B')");

/* template rows: data template 10 graphs in/out, 20 graphs proc, 30 and 40 both name theirs value */
$pdo->exec("INSERT INTO data_template_rrd VALUES
	(11,0,10,'in'),(12,0,10,'out'),(13,0,20,'proc'),(14,0,10,'IN'),(15,0,10,'OUT'),(16,0,10,''),
	(31,0,30,'value'),(41,0,40,'value'),
	(101,500,10,'in'),(102,500,10,'out'),(103,501,20,'proc'),(104,502,0,'manual'),
	(105,503,30,'value'),(106,504,40,'value'),(107,505,30,'value'),(108,506,30,'value'),(109,507,30,'value')");

$items = array(
	/* templates */
	array(0, 1, 11), array(0, 1, 12), array(0, 1, 0),
	array(0, 2, 11),
	array(0, 3, 13),
	array(0, 4, 11), array(0, 4, 13),
	array(0, 5, 14), array(0, 5, 15),
	array(0, 6, 16),
	array(0, 7, 31),
	array(0, 8, 31), array(0, 8, 41),
	/* graphs */
	array(100, 1, 101), array(100, 1, 102),
	array(101, 3, 103),
	array(102, 1, 104),
	array(103, 0, 0),
	array(104, 1, 101), array(104, 1, 102),
	array(105, 3, 103),
	array(106, 8, 105), array(106, 8, 106),
	array(107, 7, 107),
	array(108, 7, 108), array(108, 7, 109),
);

$insert = $pdo->prepare('INSERT INTO graph_templates_item (local_graph_id, graph_template_id, task_item_id) VALUES (?, ?, ?)');

foreach ($items as $item) {
	$insert->execute($item);
}

$pdo->exec('INSERT INTO graph_local VALUES (100,0,1),(101,0,3),(102,0,1),(103,0,0),(104,7,1),(105,8,3),(106,0,8),(107,0,7),(108,0,7)');
$pdo->exec("INSERT INTO snmp_query_graph VALUES (70,7,1,'Traffic Bits'),(71,7,3,'Processes from Query'),(80,8,3,'Processes'),(90,9,1,'Traffic from Another Query')");
$pdo->exec("INSERT INTO snmp_query_graph_rrd VALUES (70,'ifIn'),(70,'ifOut'),(71,'ifIn'),(71,'ifOut'),(80,'hrProc')");

cacti_fixture_source_function($root . '/lib/database.php', 'array_to_sql_or', '');
cacti_fixture_source_function($root . '/graphs.php', 'get_compatible_graph_template_ids', '');
cacti_fixture_source_function($root . '/graphs.php', 'get_common_graph_templates', '');
cacti_fixture_source_function($root . '/graphs.php', 'get_incompatible_graph_template_changes', '');
cacti_fixture_source_function($root . '/lib/template.php', 'parse_graph_template_id', '');

$compatible = array();

foreach (array(100, 101, 102, 103, 106, 107, 108) as $local_graph_id) {
	$ids = get_compatible_graph_template_ids($local_graph_id);

	if (is_array($ids)) {
		sort($ids);
	}

	$compatible[$local_graph_id] = $ids;
}

$offered = function ($graph, $local_graph_ids = array()) {
	$ids = array_column(db_fetch_assoc(get_common_graph_templates($graph, $local_graph_ids)), 'id');
	sort($ids);

	return $ids;
};

$graph_editor        = array('local_graph_id' => 100, 'graph_template_id' => 1);
$manual_editor       = array('local_graph_id' => 102, 'graph_template_id' => 1);
$empty_editor        = array('local_graph_id' => 103, 'graph_template_id' => 0);
$data_query_editor   = array('local_graph_id' => 104, 'graph_template_id' => 1);

$offers = array(
	'editor'            => $offered($graph_editor),
	'bulk_same'         => $offered($graph_editor, array(100)),
	'bulk_mixed'        => $offered($graph_editor, array(100, 101)),
	'manual_editor'     => $offered($manual_editor),
	'manual_bulk'       => $offered($manual_editor, array(102)),
	'empty_editor'      => $offered($empty_editor),
	'data_query_editor' => $offered($data_query_editor),
	'queries_a_b'       => $offered($data_query_editor, array(104, 105)),
	'queries_b_a'       => $offered(array('local_graph_id' => 105, 'graph_template_id' => 3), array(105, 104)),
);

/* every selected Graph is checked before any is changed, in either selection order */
$refused = array();

foreach (array(
	'query_a_output_a_b' => array(array(104, 105), '1_70'),
	'query_a_output_b_a' => array(array(105, 104), '1_70'),
	'query_b_output_a_b' => array(array(104, 105), '3_80'),
	'query_b_output_b_a' => array(array(105, 104), '3_80'),
	'query_a_alone'      => array(array(104), '1_70'),
	'plain_mixed'        => array(array(100, 101), '1'),
	'plain_same'         => array(array(100, 104), '1'),
) as $case => $change) {
	$refused[$case] = get_incompatible_graph_template_changes($change[0], parse_graph_template_id($change[1]));
}

/* ---------- Spike Kill statistics for an archive holding only NaN ---------- */

require_once $root . '/lib/spikekill.php';

$class  = new ReflectionClass('spikekill');
$spiker = $class->newInstanceWithoutConstructor();

foreach (array('step' => 300, 'rra_pdp' => array(0 => 1), 'ds_name' => array(0 => 'load', 1 => 'bytes'), 'rra_cf' => array(0 => 'AVERAGE'), 'strout' => '') as $property => $value) {
	$reflected = $class->getProperty($property);
	$reflected->setAccessible(true);
	$reflected->setValue($spiker, $value);
}

$nan_only = array('totalsamples' => 797, 'variance_avg' => 'NAN', 'average' => 0, 'stddev' => 0,
	'max_cutoff' => 0, 'min_cutoff' => 0, 'stddev_killed' => 0, 'variance_killed' => 0,
	'outwind_samples' => 0, 'outwind_killed' => 0);
$large    = array('totalsamples' => 600, 'numsamples' => 18, 'variance_avg' => 4, 'average' => 2500000, 'stddev' => 3,
	'max_value' => 2600000, 'min_value' => 2400000, 'max_cutoff' => 2700000, 'min_cutoff' => 2300000,
	'stddev_killed' => 0, 'variance_killed' => 0, 'outwind_samples' => 0, 'outwind_killed' => 0);

$output = $class->getMethod('outputStatistics');
$output->setAccessible(true);
$strout = $class->getProperty('strout');
$strout->setAccessible(true);

$spike = array();

foreach (array('text' => false, 'html' => true) as $mode => $html) {
	$spiker->html = $html;
	$strout->setValue($spiker, '');

	try {
		$output->invoke($spiker, array(0 => array(0 => $nan_only, 1 => $large)));
		$spike[$mode] = $strout->getValue($spiker);
	} catch (Throwable $e) {
		$spike[$mode] = 'EXCEPTION: ' . $e->getMessage();
	}
}

/* ---------- paging links ---------- */

cacti_fixture_source_function($root . '/lib/html_utility.php', 'get_page_list', '');

$paging = array(
	'query'  => get_page_list(1, 5, 10, 100, 'automation_graph_rules.php?action=edit&id=1&', 'paged', 'main'),
	'bare'   => get_page_list(1, 5, 10, 100, 'host.php', 'page', 'main'),
);

/* ---------- Data Source Profile save ---------- */

cacti_fixture_source_function($root . '/data_source_profiles.php', 'form_save', 'UiProbeProfiles');

$profiles = array();

foreach (array('rejected' => '2', 'scientific' => '1.0E-5', 'text' => 'abc') as $case => $xff) {
	probe_reset(array('id' => '0', 'save_component_profile' => '1', 'name' => 'probe', 'step' => '300',
		'heartbeat' => '600', 'x_files_factor' => $xff, 'default' => 'on'));
	\UiProbeProfiles\form_save();
	$profiles[$case] = $GLOBALS['probe_calls'];
}

/* ---------- LDAP domain save ---------- */

cacti_fixture_source_function($root . '/user_domains.php', 'form_save', 'UiProbeDomains');
cacti_fixture_source_function($root . '/user_domains.php', 'user_domains_validate_name', 'UiProbeDomains');
cacti_fixture_source_function($root . '/user_domains.php', 'user_domains_validate_port', 'UiProbeDomains');

$domains = array();

foreach (array('bad_port' => 'abc', 'good_port' => '389') as $case => $port) {
	probe_reset(array('save_component_domain_ldap' => '1', 'domain_id' => '0', 'type' => '1', 'user_id' => '0',
		'domain_name' => 'probe', 'enabled' => 'on', 'server' => 'ldap.example.com', 'port' => $port,
		'port_ssl' => '636', 'proto_version' => '3', 'encryption' => '0', 'referrals' => '0', 'mode' => '0',
		'group_member_type' => '1'));

	try {
		\UiProbeDomains\form_save();
		$domains[$case] = $GLOBALS['probe_calls'];
	} catch (RuntimeException $e) {
		$domains[$case] = array_merge($GLOBALS['probe_calls'], array('stopped:' . $e->getMessage()));
	}
}

/* ---------- realms listed under several roles ---------- */

$pdo->exec('CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER)');
$pdo->exec('CREATE TABLE external_links (id INTEGER, style TEXT, title TEXT, extendedstyle TEXT, sortorder INTEGER)');
$pdo->exec('CREATE TABLE plugin_config (directory TEXT, name TEXT)');
$pdo->exec('CREATE TABLE plugin_realms (id INTEGER, plugin TEXT, display TEXT)');

$GLOBALS['user_auth_realms'] = array(7 => 'View Graphs', 8 => 'Console Access', 10 => 'Graph Templates');
$GLOBALS['user_auth_roles']  = array('Normal User' => array(7, 8), 'Template Editor' => array(8, 10));

cacti_fixture_source_function($root . '/user_admin.php', 'user_realms_edit', '');

probe_reset(array('id' => '3'));
ob_start();
user_realms_edit('[edit: probe]');
ob_end_clean();
$realms = $GLOBALS['probe_calls'];

/* ---------- color template color removal confirmation ---------- */

$pdo->exec('CREATE TABLE color_templates (color_template_id INTEGER, name TEXT)');
$pdo->exec('CREATE TABLE color_template_items (color_template_item_id INTEGER, color_template_id INTEGER, color_id INTEGER)');
$pdo->exec('CREATE TABLE colors (id INTEGER, hex TEXT)');
$pdo->exec("INSERT INTO color_templates VALUES (4, 'Probe Template')");
$pdo->exec('INSERT INTO color_template_items VALUES (9, 4, 2)');
$pdo->exec("INSERT INTO colors VALUES (2, 'FF0000')");

cacti_fixture_source_function($root . '/color_templates_items.php', 'aggregate_color_item_remove_confirm', '');

probe_reset(array('id' => '4', 'color_id' => '9'));
ob_start();
aggregate_color_item_remove_confirm();
$color_confirm = ob_get_clean();

$GLOBALS['probe_results'] = array(
	'compatible' => $compatible,
	'offers'     => $offers,
	'refused'    => $refused,
	'spike'      => $spike,
	'paging'     => $paging,
	'profiles'   => $profiles,
	'domains'    => $domains,
	'realms'     => $realms,
	'color'      => $color_confirm,
);

/* ---------- user group settings save, which ends with exit so it runs last ---------- */

function kill_session_var($name) {
}

function reset_group_perms($group_id) {
	$GLOBALS['probe_calls'][] = 'reset_group_perms:' . $group_id;
}

function api_plugin_hook($name) {
}

register_shutdown_function(function () {
	$GLOBALS['probe_results']['groups'] = $GLOBALS['probe_calls'];

	print json_encode($GLOBALS['probe_results'], JSON_THROW_ON_ERROR);
});

cacti_fixture_source_function($root . '/user_group_admin.php', 'form_save', 'UiProbeGroups');

$GLOBALS['settings_user'] = array('general' => array(
	'selected_theme' => array('method' => 'drop_array'),
	'sizes'          => array('method' => 'textbox', 'items' => array('default_height' => array())),
));

probe_reset(array('save_component_graph_settings' => '1', 'id' => '5', 'selected_theme' => 'modern', 'default_height' => '200'));
\UiProbeGroups\form_save();
