<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\AutomationRuleFieldMatrix;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

/*
 * Coverage probe for the automation rule field checks (#9017).
 *
 * Runs the checked-in field helpers from lib/api_automation.php and the
 * unchanged item save checks of automation_graph_rules.php and
 * automation_tree_rules.php against a fixture schema. A rule item may only
 * name a column or cached data query field its editor offers, and never a
 * host SNMP credential column. The rejecting checks exit, so each runs in its
 * own process and is verified once the request has ended.
 *
 * The fields mode also runs the tree creation header lookup (#9084): every
 * alias the tree editor offers resolves against its own source, and the
 * graph match query keeps a space before its WHERE clause.
 *
 *   php AutomationRuleFieldMatrix.php [fields|graph-sensitive|graph-invalid|tree-sensitive|tree-invalid]
 */

$mode = $argv[1] ?? 'fields';
$root = realpath(dirname(__DIR__, 3));

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function grv(string $name) : mixed {
	return $GLOBALS['fixture_request'][$name] ?? '';
}

function get_client_addr() : string {
	return '192.0.2.10';
}

function raise_message(mixed $id, string $message = '', int $level = 0) : void {
	$GLOBALS['fixture_messages'][] = [$id, $message, $level];
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP') : void {
	$GLOBALS['fixture_logs'][] = [$facility, $message];
}

function header(string $header) : void {
	$GLOBALS['fixture_headers'][] = $header;
}

function db_column_exists(string $table, string $column) : bool {
	return in_array($column, $GLOBALS['fixture_columns'][$table] ?? [], true);
}

function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	if (str_contains($sql, 'FROM host_snmp_cache')) {
		return in_array($params[0], $GLOBALS['fixture_cached'], true) ? $params[0] : false;
	}

	check(str_contains($sql, 'FROM automation_graph_rules'), 'Unexpected query ' . $sql);

	return $GLOBALS['fixture_rule_queries'][$params[0]] ?? false;
}

function get_data_query_array(int $snmp_query_id) : array {
	return $GLOBALS['fixture_queries'][$snmp_query_id] ?? [];
}

function db_qstr(string $value) : string {
	return "'" . addslashes($value) . "'";
}

function db_fetch_cell(string $sql, string $column = '', bool $log = true) : mixed {
	$GLOBALS['fixture_cells'][] = $sql;

	return 'value-' . count($GLOBALS['fixture_cells']);
}

function db_fetch_assoc(string $sql, bool $log = true) : array {
	$GLOBALS['fixture_assoc'][] = $sql;

	return [];
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['fixture_tree_items'];
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function automation_function_with_pid(string $function) : string {
	return $function . '()';
}

function make_host_snnp_cache_sql() : string|false {
	return false;
}

function build_matching_objects_filter(int $rule_id, int $rule_type) : string {
	$GLOBALS['fixture_filters'][] = $rule_id;

	return "h.description LIKE '%router%'";
}

// the rule's destination exists; the database-backed automation probes cover a missing one
function api_tree_valid_parent(int $tree_id, int $parent) : bool {
	return true;
}

function create_multi_header_node(string $object, array $rule, array $tree_item, int $parent_tree_item_id) : int {
	$GLOBALS['fixture_targets'][] = $object;

	return $parent_tree_item_id + 1;
}

/**
 * Run one unchanged save check with the given field and report whether it let the save continue.
 */
function save_check(string $file, string $pattern, string $field) : bool {
	$before = count($GLOBALS['fixture_headers']);

	\cacti_fixture_source_block($file, __NAMESPACE__, $pattern, ['save' => ['rule_id' => '5', 'field' => $field]]);

	return count($GLOBALS['fixture_headers']) === $before && $GLOBALS['fixture_messages'] === [];
}

$GLOBALS['fixture_columns'] = [
	'host'                  => ['description', 'hostname', 'notes', 'snmp_community', 'snmp_version'],
	'host_template'         => ['name'],
	'sites'                 => ['name', 'city', 'notes'],
	'graph_templates'       => ['name'],
	'graph_local'           => ['snmp_index'],
	'graph_templates_graph' => ['title', 'title_cache'],
];
$GLOBALS['fixture_cached']       = ['ifAlias'];
$GLOBALS['fixture_rule_queries'] = [5 => 1];
$GLOBALS['fixture_queries']      = [
	1 => ['fields' => [
		'ifName'     => ['direction' => 'input'],
		'ifIndex'    => ['direction' => 'input-output'],
		'ifInOctets' => ['direction' => 'output'],
	]],
];
$GLOBALS['fixture_request']  = ['id' => 5, 'item_id' => 9];
$GLOBALS['fixture_messages'] = [];
$GLOBALS['fixture_logs']     = [];
$GLOBALS['fixture_headers']  = [];

foreach (['api_automation_sensitive_host_columns', 'cacti_automation_is_sensitive_host_field', 'cacti_automation_rule_field_is_valid', 'cacti_automation_graph_rule_field_is_valid', 'api_automation_column_exists', 'automation_tree_header_field_sql', 'create_all_header_nodes', 'get_matching_graphs'] as $helper) {
	\cacti_fixture_source_function($root . '/lib/api_automation.php', $helper, __NAMESPACE__);
}

$graphFile = $root . '/automation_graph_rules.php';
$treeFile  = $root . '/automation_tree_rules.php';

// The graph rule item (action) save check: credentials first, then the field.
$graphItemCheck = '/^(\\t\\t\\/\\/ Test for SQL injections and sensitive credential columns\\n\\t\\tif \\(cacti_automation_is_sensitive_host_field\\(.*?\\n\\t\\t\\/\\/ an input field of the rule.*?\\n\\t\\t\\}\\n)/ms';
// The graph and tree match item save checks.
$matchItemCheck = "/^(\\t\\tif \\(!cacti_automation_rule_field_is_valid\\(\\\$save\\['field'\\]\\)\\) \\{\\n.*?\\n\\t\\t\\}\\n)/ms";
// The tree rule item (action) save check: credentials first, then the field.
$treeItemCheck = "/^(\\t\\tif \\(cacti_automation_is_sensitive_host_field\\(\\\$save\\['field'\\]\\)\\) \\{\\n.*?\\n\\t\\t\\/\\/ a site, device.*?\\n\\t\\t\\}\\n)/ms";

$rejections = [
	'graph-sensitive' => [$graphFile, $graphItemCheck, 'h.snmp_community', 'Invalid or restricted field specified in Graph automation', 'Restricted credential field specified in Graph Automation', 'automation_graph_rules.php?header=false&action=edit&id=5'],
	'graph-invalid'   => [$graphFile, $graphItemCheck, "ifName' OR 1=1", 'An attempt was made to perform a SQL injection in Graph automation', 'SQL Injection in Graph Automation', 'automation_graph_rules.php?header=false&action=edit&id=5'],
	'tree-sensitive'  => [$treeFile, $treeItemCheck, 'snmp_priv_passphrase', 'Invalid or restricted field specified in Graph Tree automation', 'Restricted credential field specified in Graph Tree Automation', 'automation_tree_rules.php?header=false&action=edit&id=5'],
	'tree-invalid'    => [$treeFile, $treeItemCheck, 'h.missing', 'An attempt was made to perform a SQL injection in Graph Tree automation', 'SQL Injection in Graph Tree Automation', 'automation_tree_rules.php?header=false&action=edit&id=5'],
];

if (isset($rejections[$mode])) {
	[$file, $pattern, $field, $message, $log, $location] = $rejections[$mode];

	register_shutdown_function(static function () use ($mode, $message, $log, $location) : void {
		check($GLOBALS['fixture_messages'] === [['sql_injection', $message, MESSAGE_LEVEL_ERROR]], $mode . ': the save was not refused with its message');
		check(count($GLOBALS['fixture_logs']) === 1 && $GLOBALS['fixture_logs'][0][0] === 'SECURITY' && str_contains($GLOBALS['fixture_logs'][0][1], $log) && str_contains($GLOBALS['fixture_logs'][0][1], '192.0.2.10'), $mode . ': the refusal was not logged as a security event');
		check($GLOBALS['fixture_headers'] === ['Location: ' . $location], $mode . ': the refusal did not return to the rule');
		print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";
	});

	save_check($file, $pattern, $field);

	throw new \RuntimeException($mode . ': the save check let the field through');
}

check($mode === 'fields', 'Unknown mode ' . $mode);

// Credential columns are recognised with or without a table alias.
foreach (['snmp_community', 'snmp_username', 'snmp_password', 'snmp_auth_protocol', 'snmp_priv_passphrase', 'snmp_priv_protocol', 'snmp_context', 'snmp_engine_id'] as $column) {
	check(cacti_automation_is_sensitive_host_field($column), $column . ' is not a credential column');
	check(cacti_automation_is_sensitive_host_field('h.' . $column), 'h.' . $column . ' is not a credential column');
	check(cacti_automation_is_sensitive_host_field(' HT.' . strtoupper($column) . ' '), 'An aliased upper case ' . $column . ' is not a credential column');
}

foreach (['h.description', 'snmp_version', '', null] as $field) {
	check(!cacti_automation_is_sensitive_host_field($field), var_export($field, true) . ' was taken for a credential column');
}

// Every alias the rule editors offer is accepted when the column exists.
foreach (['h.description', 'ht.name', 's.name', 's.city', 'gt.name', 'gtg.title_cache', 'gl.snmp_index', 'hsc.ifAlias', 'description', 'ifAlias', 'snmp_index'] as $field) {
	check(cacti_automation_rule_field_is_valid($field), $field . ' was refused');
}

// Unknown aliases, missing columns, credentials and SQL are refused.
foreach (['', 'h.', 'x.description', 's.description', 'hsc.ifName', 'h.missing', 'missing', 'h.h.description', "description' OR 1=1 -- ", 'description)', 'h.desc ription', "ifAlias\n", 'h.snmp_community', 'hsc.snmp_community'] as $field) {
	check(!cacti_automation_rule_field_is_valid($field), var_export($field, true) . ' was accepted');
}

// A graph rule item may name an input field of the rule's data query before any device is polled.
check(cacti_automation_graph_rule_field_is_valid(5, 'ifName'), 'A query input field was refused');
check(cacti_automation_graph_rule_field_is_valid(5, 'ifIndex'), 'A query input-output field was refused');
check(!cacti_automation_graph_rule_field_is_valid(5, 'ifInOctets'), 'A query output field was accepted');
check(!cacti_automation_graph_rule_field_is_valid(6, 'ifName'), 'A rule without a data query accepted a query field');
check(cacti_automation_graph_rule_field_is_valid(5, 'ifAlias'), 'A cached field was refused');
check(cacti_automation_graph_rule_field_is_valid(5, 'h.description'), 'A device column was refused');
check(!cacti_automation_graph_rule_field_is_valid(5, 'snmp_community'), 'A credential column was accepted');
check(!cacti_automation_graph_rule_field_is_valid(5, "ifName'"), 'A quoted field was accepted');

// The page save checks let the fields their editors offer through.
check(save_check($graphFile, $graphItemCheck, 'ifName'), 'The graph rule item save refused a query input field');
check(save_check($graphFile, $graphItemCheck, ''), 'The graph rule item save refused an empty field');
check(save_check($graphFile, $matchItemCheck, 'h.description'), 'The graph match item save refused a device column');
check(save_check($treeFile, $matchItemCheck, 'ht.name'), 'The tree match item save refused a template column');
check(save_check($treeFile, $treeItemCheck, AUTOMATION_TREE_ITEM_TYPE_STRING), 'The tree rule item save refused a string item');
check(save_check($treeFile, $treeItemCheck, 'hsc.ifAlias'), 'The tree rule item save refused a cached field');
check($GLOBALS['fixture_logs'] === [], 'An accepted field was logged as a security event');

// Tree creation headers resolve each alias against its own source (#9084).
check(automation_tree_header_field_sql('s.name', TREE_ITEM_TYPE_HOST) === "COALESCE(s.name, '')", 'A site header was not read from the site');
check(automation_tree_header_field_sql('h.description', TREE_ITEM_TYPE_GRAPH) === "COALESCE(h.description, '')", 'A device header was not read from the device');

// Unprefixed columns keep the table they resolved to before sites was joined.
foreach ([['description', TREE_ITEM_TYPE_HOST, 'h.description'], ['notes', TREE_ITEM_TYPE_HOST, 'h.notes'], ['name', TREE_ITEM_TYPE_HOST, 'ht.name'], ['title_cache', TREE_ITEM_TYPE_GRAPH, 'gtg.title_cache']] as [$field, $leaf, $qualified]) {
	check(automation_tree_header_field_sql($field, $leaf) === "COALESCE($qualified, '')", 'The unprefixed ' . $field . ' was not read from ' . $qualified);
}

foreach (['hsc.ifAlias', 'ifAlias'] as $field) {
	$device = automation_tree_header_field_sql($field, TREE_ITEM_TYPE_HOST);
	$graph  = automation_tree_header_field_sql($field, TREE_ITEM_TYPE_GRAPH);

	check(is_string($device) && str_starts_with($device, 'COALESCE(') && str_contains($device, 'hsc_f.host_id = h.id') && str_contains($device, "hsc_f.field_name = 'ifAlias'") && !str_contains($device, 'GROUP BY'), $field . ' was not read with one device lookup');
	check(is_string($graph) && str_starts_with($graph, 'COALESCE(CASE') && str_contains($graph, 'hsc_f.snmp_index = gl.snmp_index') && str_contains($graph, 'hsc_f.snmp_query_id = gl.snmp_query_id') && str_contains($graph, 'ELSE (SELECT MAX'), $field . ' was not read from the graph index');
}

foreach (['h.snmp_community', 'hsc.snmp_community', 's.description', 'hsc.ifName', "s.name' OR 1=1"] as $field) {
	check(automation_tree_header_field_sql($field, TREE_ITEM_TYPE_HOST) === false, var_export($field, true) . ' was accepted as a header');
}

$GLOBALS['automation_tree_header_types'] = [AUTOMATION_TREE_ITEM_TYPE_STRING => 'Fixed String'];
$GLOBALS['fixture_tree_items']           = [
	['field' => 's.name'],
	['field' => 'hsc.ifAlias'],
	['field' => AUTOMATION_TREE_ITEM_TYPE_STRING],
	['field' => 'h.snmp_community'],
];
$GLOBALS['fixture_cells']    = [];
$GLOBALS['fixture_filters']  = [];
$GLOBALS['fixture_targets']  = [];
$GLOBALS['fixture_messages'] = [];
$GLOBALS['fixture_logs']     = [];

foreach ([TREE_ITEM_TYPE_HOST => 'WHERE h.id=7 ', TREE_ITEM_TYPE_GRAPH => 'WHERE gl.id=7 '] as $leaf => $where) {
	$GLOBALS['fixture_cells']   = [];
	$GLOBALS['fixture_targets'] = [];

	$parent = create_all_header_nodes(7, ['id' => 3, 'tree_item_id' => 0, 'leaf_type' => $leaf]);

	check($parent === 4, 'The header chain was not built for leaf ' . $leaf);
	check(count($GLOBALS['fixture_cells']) === 2, 'Each column header was not read with one query for leaf ' . $leaf);

	foreach ($GLOBALS['fixture_cells'] as $sql) {
		check(str_contains($sql, 'LEFT JOIN sites AS s') && str_contains($sql, $where) && !str_contains($sql, ' AND ('), 'A header query did not join sites or reapplied the match filter: ' . $sql);
	}

	check(str_starts_with($GLOBALS['fixture_cells'][0], "SELECT COALESCE(s.name, '') AS source "), 'The site header did not read the site name');
	check(str_contains($GLOBALS['fixture_cells'][1], 'hsc_f.field_name = \'ifAlias\''), 'The cached header did not read the cached field');
	check($GLOBALS['fixture_targets'] === ['value-1', 'value-2', 'Fixed String', ''], 'The headers did not receive their values: ' . json_encode($GLOBALS['fixture_targets']));
}

check($GLOBALS['fixture_filters'] === [], 'The header lookup applied the match filter again');
check(count($GLOBALS['fixture_messages']) === 2 && $GLOBALS['fixture_messages'][0][0] === 'sql_injection', 'A credential header was not refused');

// The tree creation preview reads each header through the same expression.
$previewBlock                = '/^(\t\$source_sql = automation_tree_header_field_sql\(\$item\[\'field\'\], \(int\) \$leaf_type\);\n.*?\n\t\}\n)/ms';
$GLOBALS['fixture_messages'] = [];
$preview                     = \cacti_fixture_source_block($root . '/lib/api_automation.php', __NAMESPACE__, $previewBlock, ['item' => ['field' => 'hsc.ifAlias'], 'leaf_type' => (string) TREE_ITEM_TYPE_GRAPH]);
check(str_contains($preview['sql_field'], 'hsc_f.snmp_index = gl.snmp_index') && str_ends_with($preview['sql_field'], ' AS source '), 'The preview did not read the cached header from the graph index');
$preview = \cacti_fixture_source_block($root . '/lib/api_automation.php', __NAMESPACE__, $previewBlock, ['item' => ['field' => 's.snmp_community'], 'leaf_type' => (string) TREE_ITEM_TYPE_HOST]);
check($preview['sql_field'] === '"SQL Injection" AS source ' && count($GLOBALS['fixture_messages']) === 1, 'The preview did not refuse a credential header');

// The graph match query keeps a space between its last join and WHERE.
$GLOBALS['fixture_assoc'] = [];
get_matching_graphs(['id' => 3], AUTOMATION_RULE_TYPE_TREE_MATCH, 'gl.id=7');
check(count($GLOBALS['fixture_assoc']) === 1 && preg_match('/ht\.id\s+WHERE gl\.id=gtg\.local_graph_id AND /', $GLOBALS['fixture_assoc'][0]) === 1, 'The graph match query glued WHERE to the join: ' . ($GLOBALS['fixture_assoc'][0] ?? ''));

print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";
