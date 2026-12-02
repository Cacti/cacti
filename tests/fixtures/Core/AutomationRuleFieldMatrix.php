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

/**
 * Run one unchanged save check with the given field and report whether it let the save continue.
 */
function save_check(string $file, string $pattern, string $field) : bool {
	$before = count($GLOBALS['fixture_headers']);

	\cacti_fixture_source_block($file, __NAMESPACE__, $pattern, ['save' => ['rule_id' => '5', 'field' => $field]]);

	return count($GLOBALS['fixture_headers']) === $before && $GLOBALS['fixture_messages'] === [];
}

$GLOBALS['fixture_columns'] = [
	'host'                  => ['description', 'hostname', 'snmp_community', 'snmp_version'],
	'host_template'         => ['name'],
	'sites'                 => ['name', 'city'],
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

foreach (['api_automation_sensitive_host_columns', 'cacti_automation_is_sensitive_host_field', 'cacti_automation_rule_field_is_valid', 'cacti_automation_graph_rule_field_is_valid'] as $helper) {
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

print json_encode(['passed' => $mode], JSON_THROW_ON_ERROR) . "\n";
