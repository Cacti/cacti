<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * Copies one graph's items into an aggregate graph and prints the legend texts
 * that were saved, as JSON.
 *
 * argv: JSON list of legend texts.
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

$root  = dirname(__DIR__, 3);
$items = $saved = [];

foreach (json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR) as $index => $text) {
	$items[] = [
		'id'                        => $index + 1,
		'graph_type_id'             => 9,
		'cdef_id'                   => 0,
		'color_id'                  => 0,
		'hard_return'               => 'on',
		'consolidation_function_id' => 1,
		'sequence'                  => $index + 1,
		'text_format'               => $text
	];
}

define('CACTI_PATH_LIBRARY', $root . '/lib');

require $root . '/include/global_constants.php';

foreach (['cacti_log', 'get_hash_graph_template', 'read_config_option'] as $function) {
	eval('function ' . $function . '(...$args) { return ""; }');
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return cacti_sizeof($value);
}

// the device's own values; every other device column is empty here
function substitute_host_data(string $text, string $left, string $right, int $host_id) : string {
	return strtr($text, ['|host_description|' => 'router', '|host_snmp_community|' => 'sample-community', '|host_snmp_password|' => 'sample-password']);
}

// the CDEF that the aggregate needs already exists
function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	return 1;
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return str_contains($sql, 'graph_templates_item') ? $GLOBALS['items'] : [];
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return ['host_id' => 3, 'graph_template_id' => 0, 'snmp_query_id' => 0, 'snmp_index' => ''];
}

function sql_save(array $save, string $table) : int {
	$GLOBALS['saved'][] = $save['text_format'];

	return 1;
}

$struct_graph_item = $graph_item_types = [];

cacti_fixture_source_function($root . '/lib/variables.php', 'strip_credential_variables', '');

// the function includes its own file, so the library is loaded as a whole
require $root . '/lib/aggregate.php';
require $root . '/lib/api_aggregate.php';

aggregate_graphs_insert_graph_items(5, 4, 0, [], [], 1, 0, [], [], [], 0, '', 'on', AGGREGATE_TOTAL_NONE);

print json_encode($saved, JSON_THROW_ON_ERROR);
