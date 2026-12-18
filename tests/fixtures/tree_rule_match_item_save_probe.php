<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

namespace TreeRuleMatchItemSaveFixture;

/*
 * Saves a rule match item with the given operation and field, and reports
 * whether the item was saved or rejected by the field-name guard.
 * argv[3] picks the page: tree (automation_tree_rules_form_save(), the
 * default) or graph (save() in automation_graph_rules.php).
 */

require dirname(__DIR__, 2) . '/include/global_constants.php';
require dirname(__DIR__) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__) . '/Helpers/SourceSlice.php';

// argv[4] picks the form: match (the default), graph_rule_item or tree_rule_item
$component = 'save_component_automation_' . ($argv[4] ?? 'match') . '_item';
$request = [
	$component => '1',
	'id' => '5',
	'item_id' => '0',
	'sequence' => '2',
	'operation' => $argv[1] ?? (string) AUTOMATION_OPER_RIGHT_BRACKET,
	'field' => $argv[2] ?? '',
	'operator' => '0',
	'pattern' => '',
];
$saved = [];
$messages = [];
$security = [];
$location = '';

$page = $argv[3] ?? 'tree';
\cacti_fixture_source_function(dirname(__DIR__, 2) . '/automation_' . $page . '_rules.php',
	$page === 'graph' ? 'save' : 'automation_tree_rules_form_save', __NAMESPACE__);

function isset_request_var(string $name): bool {
	return isset($GLOBALS['request'][$name]);
}

function isempty_request_var(string $name): bool {
	return empty($GLOBALS['request'][$name]);
}

function get_request_var(string $name, mixed $default = ''): mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

function get_nfilter_request_var(string $name, mixed $default = ''): mixed {
	return $GLOBALS['request'][$name] ?? $default;
}

function get_filter_request_var(string $name): int {
	return (int) ($GLOBALS['request'][$name] ?? 0);
}

function form_input_validate(mixed $value, string $name, string $regex, bool $allow_nulls, int $code): mixed {
	return $value;
}

function db_fetch_cell_prepared(string $sql, array $params): int|string|false {
	if (str_contains($sql, 'host_snmp_cache')) {
		// a data query field the cache knows
		return $params[0] === 'ifName' ? 'ifName' : false;
	}
	if (str_contains($sql, 'FROM automation_tree_rules')) {
		// argv[5] is the leaf type of the rule, a Graph Rule by default
		return $GLOBALS['argv'][5] ?? (string) TREE_ITEM_TYPE_GRAPH;
	}
	return 5;
}

function cacti_automation_is_sensitive_host_field(string $field): bool {
	return preg_replace('/^(?:ht|h|gt)\./', '', $field) === 'snmp_community';
}

function db_column_exists(string $table, string $column): bool {
	return ($table === 'host' && in_array($column, ['description', 'hostname', 'snmp_community'], true)) ||
		($table === 'graph_templates_graph' && in_array($column, ['title', 'title_cache'], true));
}

function raise_message(mixed $id, mixed ...$args): void {
	$GLOBALS['messages'][] = $id;
}

function is_error_message(): bool {
	return false;
}

function cacti_log(mixed $message, mixed ...$args): void {
	$GLOBALS['security'][] = $message;
}

function get_client_addr(): string {
	return '192.0.2.1';
}

function __(string $text, mixed ...$args): string {
	return $text;
}

function sql_save(array $save, string $table): int {
	$GLOBALS['saved'][] = $save;
	return 9;
}

function header(string $value): void {
	$GLOBALS['location'] = $value;
}

register_shutdown_function(static function (): void {
	print json_encode(['saved' => $GLOBALS['saved'], 'messages' => $GLOBALS['messages'],
		'security' => $GLOBALS['security'], 'location' => $GLOBALS['location']], JSON_THROW_ON_ERROR) . PHP_EOL;
	exit(0);
});

if ($page === 'graph') {
	save();
} else {
	automation_tree_rules_form_save();
}
