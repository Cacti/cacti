<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$filter = dirname(__DIR__, 3) . '/fixtures/rule_item_filter_sql_probe.php';
$save = dirname(__DIR__, 3) . '/fixtures/tree_rule_match_item_save_probe.php';

$item = static fn (int $operation, string $field): array => ['operation' => $operation, 'field' => $field,
	'operator' => AUTOMATION_OP_CONTAINS, 'pattern' => 'e'];

test('Graph Rule items with fields build a filter that runs', function () use ($filter, $item): void {
	$result = cacti_test_isolated_probe($filter, [json_encode([
		$item(AUTOMATION_OPER_NULL, 'ifName'),
		$item(AUTOMATION_OPER_AND, 'ifAlias'),
	])]);
	expect($result['error'])->toBe('')
		->and($result['rows'])->toBe(1); // eth0 on both fields
});

test('a closing bracket without a field builds a filter that runs', function () use ($filter, $item): void {
	$result = cacti_test_isolated_probe($filter, [json_encode([
		$item(AUTOMATION_OPER_LEFT_BRACKET, 'ifName'),
		$item(AUTOMATION_OPER_OR, 'ifAlias'),
		$item(AUTOMATION_OPER_RIGHT_BRACKET, ''),
	])]);
	expect($result['error'])->toBe('')
		->and($result['rows'])->toBe(2); // eth0 by name, wan0 by alias
});

test('a Graph Rule item without a field is saved for every operation', function (string $form, string $operation) use ($save): void {
	$result = cacti_test_isolated_probe($save, [$operation, '', 'graph', $form]);
	expect($result['saved'])->toHaveCount(1)
		->and($result['messages'])->toBe([1])
		->and($result['security'])->toBe([]);
})->with(['graph_rule', 'match'])->with([
	'none' => ['0'],
	'AND' => ['1'],
	'OR' => ['2'],
	'(' => ['3'],
	')' => ['4'],
]);

test('a Graph Rule item with a data query field is saved', function () use ($save): void {
	$result = cacti_test_isolated_probe($save, ['1', 'ifName', 'graph', 'graph_rule']);
	expect($result['saved'][0]['field'])->toBe('ifName')
		->and($result['messages'])->toBe([1]);
});

test('a Tree Rule match item on a GTG title column it offers is saved', function (string $field) use ($save): void {
	$result = cacti_test_isolated_probe($save, ['1', $field, 'tree', 'match']);
	expect($result['saved'])->toHaveCount(1)
		->and($result['saved'][0]['field'])->toBe($field)
		->and($result['messages'])->toBe([1])
		->and($result['security'])->toBe([]);
})->with(['gtg.title', 'gtg.title_cache']);

test('a Tree Rule match item on an unknown GTG column is still refused', function () use ($save): void {
	$result = cacti_test_isolated_probe($save, ['1', 'gtg.no_such_column', 'tree', 'match']);
	expect($result['saved'])->toBe([])
		->and($result['messages'])->toBe(['sql_injection']);
});

test('a Device Tree Rule match item on a GTG title column is refused', function (string $field) use ($save): void {
	$result = cacti_test_isolated_probe($save, ['1', $field, 'tree', 'match', (string) TREE_ITEM_TYPE_HOST]);
	expect($result['saved'])->toBe([])
		->and($result['messages'])->toBe(['sql_injection']);
})->with(['gtg.title', 'gtg.title_cache']);

test('a Tree Rule match item on a GTG column name under another alias is refused', function (string $field) use ($save): void {
	$result = cacti_test_isolated_probe($save, ['1', $field, 'tree', 'match']);
	expect($result['saved'])->toBe([])
		->and($result['messages'])->toBe(['sql_injection']);
})->with(['title', 'h.title_cache', 'gt.title']);

test('a Tree Rule match item on a device column is still saved', function () use ($save): void {
	$result = cacti_test_isolated_probe($save, ['1', 'h.description', 'tree', 'match', (string) TREE_ITEM_TYPE_HOST]);
	expect($result['saved'][0]['field'])->toBe('h.description')
		->and($result['messages'])->toBe([1]);
});

/*
 * Tree Rule action items have no operation: each is one header level, built
 * as its own SELECT. An empty field becomes NULL AS source there, so it can
 * not break the SQL, and the save keeps accepting it.
 */
test('a Tree Rule action item without a field is still saved', function () use ($save): void {
	$result = cacti_test_isolated_probe($save, ['0', '', 'tree', 'tree_rule']);
	expect($result['saved'])->toHaveCount(1)
		->and($result['saved'][0])->not->toHaveKey('operation')
		->and($result['messages'])->toBe([1]);
});

test('the header query selects NULL for a Tree Rule action item without a field', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/tree_header_query_probe.php', ['']);
	expect($result['error'])->toBe('')
		->and($result['sql'])->toStartWith('SELECT NULL AS source FROM host')
		->and($result['target'])->toBeNull();
});

test('the header query reads a known host field of a Tree Rule action item', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/tree_header_query_probe.php', ['description']);
	expect($result['error'])->toBe('')
		->and($result['sql'])->toStartWith('SELECT description AS source FROM host')
		->and($result['target'])->toBe('core router');
});

test('the header query does not read an unknown or credential field', function (string $field): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/tree_header_query_probe.php', [$field]);
	expect($result['error'])->toBe('')
		->and($result['sql'])->toStartWith('SELECT NULL AS source FROM host')
		->and($result['target'])->toBeNull();
})->with(['nosuchcolumn', 'snmp_community', 'description) UNION SELECT 1 --']);
