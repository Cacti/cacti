<?php
// Copyright (C) 2026 The Cacti Group. Licensed under GPL-2.0-or-later.
namespace CactiDataSourceDataTypeFixture;

use RuntimeException;

/*
 * Request-coverage probe for the Data Sources list Data Type column and filter
 * (#9099). data_sources() and create_data_sources_filter() are loaded from
 * data_sources.php in isolation with their database and rendering boundaries
 * stubbed. The probe drives the unfiltered list and a Data Type filtered
 * orphan list, and checks that only the filtered row count joins data_input.
 */

require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

foreach (['SCRIPT' => 1, 'SNMP' => 2, 'SNMP_QUERY' => 3, 'SCRIPT_QUERY' => 4, 'PHP_SCRIPT_SERVER' => 5, 'QUERY_SCRIPT_SERVER' => 6] as $name => $value) {
	if (!defined('DATA_INPUT_TYPE_' . $name)) {
		define('DATA_INPUT_TYPE_' . $name, $value);
	}
}

foreach (['MAX_DISPLAY_PAGES' => 21, 'SESS_USER_ID' => 'sess_user_id', 'FILTER_VALIDATE_IS_REGEX' => 99999] as $name => $value) {
	if (!defined($name)) {
		define($name, $value);
	}
}

$_SESSION = ['sess_user_id' => 1];

$GLOBALS['input_types'] = [
	DATA_INPUT_TYPE_SNMP_QUERY        => 'SNMP Query',
	DATA_INPUT_TYPE_PHP_SCRIPT_SERVER => 'Script Server',
];
$GLOBALS['item_rows']             = [10 => '10'];
$GLOBALS['page_refresh_interval'] = [];
$GLOBALS['actions']               = [];
$GLOBALS['sampling_intervals']    = [];

$GLOBALS['fixture'] = ['request' => [], 'counts' => [], 'lists' => [], 'cells' => []];

function grv($name, $default = '') {
	return $GLOBALS['fixture']['request'][$name] ?? '';
}
function gfrv($name, $filter = FILTER_VALIDATE_INT, $options = []) {
	return grv($name);
}
function gnrv($name) {
	return grv($name);
}
function isrv($name) {
	return isset($GLOBALS['fixture']['request'][$name]);
}
function ierv($name) {
	return isrv($name) && empty($GLOBALS['fixture']['request'][$name]);
}
function __($text, ...$args) {
	return $args !== [] ? @vsprintf($text, $args) : $text;
}
function cacti_sizeof($value): int {
	return is_countable($value) ? count($value) : 0;
}
function read_config_option($name, $force = false) {
	return 10;
}
function get_order_string() {
	return 'ORDER BY ' . grv('sort_column') . ' ' . grv('sort_direction');
}
function get_total_row_data($user_id, $sql, $sql_params = [], $class = '', $timeout = 86400) {
	$GLOBALS['fixture']['counts'][] = ['sql' => $sql, 'params' => $sql_params];

	return 3;
}
function db_fetch_assoc($sql) {
	return [];
}
function db_fetch_assoc_prepared($sql, $params = []) {
	if (!str_contains($sql, 'FROM data_local AS dl')) {
		return [];
	}

	$GLOBALS['fixture']['lists'][] = ['sql' => $sql, 'params' => $params];

	$row = ['name_cache' => 'Source', 'active' => 'on', 'rrd_step' => 300, 'data_template_name' => 'Template', 'host_id' => 1, 'data_source_profile_id' => 1];

	return [
		['local_data_id' => 1, 'type_id' => DATA_INPUT_TYPE_SNMP_QUERY] + $row,
		['local_data_id' => 2, 'type_id' => DATA_INPUT_TYPE_PHP_SCRIPT_SERVER] + $row,
		['local_data_id' => 3, 'type_id' => null] + $row,
	];
}
function db_fetch_row_prepared($sql, $params = []) {
	return [];
}
function db_fetch_cell_prepared($sql, $params = []) {
	return '';
}
function array_rekey($array, $key, $value) {
	return [];
}
function draw_data_source_filter($render = false): void {
	// the filter definition is exercised directly below
}
function html_nav_bar(...$args) {
	return '';
}
function form_start(...$args): void {
	// rendering boundary
}
function form_end(...$args): void {
	// rendering boundary
}
function html_start_box(...$args): void {
	// rendering boundary
}
function html_end_box(...$args): void {
	// rendering boundary
}
function html_header_sort_checkbox($display_text, ...$args): void {
	$GLOBALS['fixture']['headers'] = array_keys($display_text);
}
function api_data_source_deletable($local_data_id) {
	return true;
}
function htmle($value): string {
	return htmlspecialchars((string) $value, ENT_QUOTES);
}
function api_plugin_hook_function($hook, $data) {
	return $data;
}
function filter_value($value, $filter, $url = '') {
	return $value;
}
function get_graphs_aggregates_url($local_data_id) {
	return '';
}
function get_poller_interval($seconds, $data_source_profile_id) {
	return 'Every 5 Minutes';
}
function form_alternate_row(...$args): void {
	// rendering boundary
}
function form_selectable_cell($contents, $id, ...$args): void {
	$GLOBALS['fixture']['cells'][$id][] = $contents;
}
function form_checkbox_cell(...$args): void {
	// rendering boundary
}
function form_end_row(): void {
	// rendering boundary
}
function draw_actions_dropdown($actions): void {
	// rendering boundary
}

cacti_fixture_source_function(dirname(__DIR__, 2) . '/data_sources.php', 'data_sources', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 2) . '/data_sources.php', 'create_data_sources_filter', __NAMESPACE__);

function expect(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}
}

function run_list(array $request) : array {
	$GLOBALS['fixture'] = ['request' => $request + ['rows' => 10, 'page' => 1, 'sort_column' => 'name_cache', 'sort_direction' => 'ASC', 'rfilter' => '', 'host_id' => -1, 'site_id' => -1, 'template_id' => -1, 'profile' => -1, 'status' => -1], 'counts' => [], 'lists' => [], 'cells' => []];

	ob_start();
	data_sources();
	ob_end_clean();

	return $GLOBALS['fixture'];
}

$join = 'LEFT JOIN data_input AS di ON di.id = dtd.data_input_id';

// Unfiltered: the column needs data_input, the row count does not
$plain = run_list(['input_type' => -1, 'orphans' => '']);
expect(!str_contains($plain['counts'][0]['sql'], 'data_input'), 'an unfiltered row count must not join data_input');
expect(str_contains($plain['lists'][0]['sql'], $join), 'the list query must join data_input for the Data Type column');
expect(str_contains($plain['lists'][0]['sql'], 'di.type_id'), 'the list query must select di.type_id');
expect(!str_contains($plain['lists'][0]['sql'], 'di.type_id = ?'), 'an unfiltered list must not filter on di.type_id');
expect(in_array('type_id', $plain['headers'], true), 'the Data Type column header must be sortable on type_id');
expect(in_array('SNMP Query', $plain['cells'][1], true), 'a known type must show its label');
expect(in_array('Script Server', $plain['cells'][2], true), 'a known type must show its label');
expect(in_array('None', $plain['cells'][3], true), 'a source without a Data Input Method must show None');

// Filtered orphan list: the count joins data_input and both queries bind the type
$filtered = run_list(['input_type' => DATA_INPUT_TYPE_PHP_SCRIPT_SERVER, 'orphans' => 'true']);

foreach (['row count' => $filtered['counts'][0], 'list' => $filtered['lists'][0]] as $label => $query) {
	expect(str_contains($query['sql'], $join), 'a Data Type filtered ' . $label . ' must join data_input');
	expect(str_contains($query['sql'], 'di.type_id = ?'), 'a Data Type filtered ' . $label . ' must filter on di.type_id');
	expect(in_array(DATA_INPUT_TYPE_PHP_SCRIPT_SERVER, $query['params'], true), 'a Data Type filtered ' . $label . ' must bind the type');
}

// The filter offers All plus every shared input type label
$filter = create_data_sources_filter('sess_ds')['rows'][1]['input_type'];
expect($filter['friendly_name'] === 'Data Type', 'the filter must be labelled Data Type');
expect($filter['array'] === ['-1' => 'All'] + $GLOBALS['input_types'], 'the filter must list All plus the shared input types');

print json_encode(['data_type_scenarios' => 3], JSON_THROW_ON_ERROR) . "\n";
