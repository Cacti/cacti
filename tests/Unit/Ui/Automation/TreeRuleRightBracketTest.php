<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/tree_rule_match_item_save_probe.php';

test('a closing bracket Tree Rule match item without a field is saved', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [(string) 4, '']);
	expect($result['security'])->toBe([])
		->and($result['saved'])->toHaveCount(1)
		->and($result['saved'][0]['field'])->toBe('')
		->and($result['messages'])->toBe([1]);
});

test('a match item without a field is saved for a joiner or bracket, and on Tree Rules refused without an operation', function (string $page, string $operation, bool $saved) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [$operation, '', $page]);
	if ($saved) {
		expect($result['saved'])->toHaveCount(1)
			->and($result['messages'])->toBe([1]);
	} else {
		expect($result['saved'])->toBe([])
			->and($result['messages'])->toBe(['field_invalid'])
			->and($result['security'])->toBe([]);
	}
})->with([
	'tree none' => ['tree', '0', false],
	'tree empty operation' => ['tree', '', false],
	'tree AND' => ['tree', '1', true],
	'tree OR' => ['tree', '2', true],
	'tree (' => ['tree', '3', true],
	'tree )' => ['tree', '4', true],
	'graph none' => ['graph', '0', true],
	'graph AND' => ['graph', '1', true],
	'graph OR' => ['graph', '2', true],
	'graph (' => ['graph', '3', true],
	'graph )' => ['graph', '4', true],
]);

test('a Graph Rule match item with a known host field is saved', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['1', 'h.description', 'graph']);
	expect($result['security'])->toBe([])
		->and($result['saved'][0]['field'])->toBe('h.description');
});

test('a Tree Rule match item with a known host field is saved', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['1', 'h.description']);
	expect($result['security'])->toBe([])
		->and($result['saved'][0]['field'])->toBe('h.description');
});

test('a Tree Rule match item with an unknown or malformed field is still refused', function (string $field) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['1', $field]);
	expect($result['saved'])->toBe([])
		->and($result['messages'])->toBe(['sql_injection'])
		->and($result['security'])->toHaveCount(1);
})->with(['h.nosuchcolumn', 'h.description OR 1', 'x.description', 'h.snmp_community']);

test('the Tree Rule item form disables the field for a closing bracket', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/tree_rule_item_edit_probe.php');
	$script = $result['script'];

	// No browser is available, so the script the page prints is checked for its shape instead of
	// being run. Inside toggle_operation() the Operation control is compared with the closing
	// bracket value that PHP printed, and the Field control is then disabled. Whitespace and
	// quote style are free.
	$bracket = '(' . preg_quote((string) AUTOMATION_OPER_RIGHT_BRACKET, '/') . ')';
	$tokens  = [
		'/function\s+toggle_operation\s*\(\s*\)\s*\{/',
		'/\$\(\s*[\'"]#operation[\'"]\s*\)\s*\.val\(\s*\)\s*==\s*[\'"]' . $bracket . '[\'"]/',
		'/\$\(\s*[\'"]#field[\'"]\s*\)\s*\.prop\(\s*[\'"]disabled[\'"]\s*,\s*true\s*\)/',
	];
	$offset = 0;

	foreach ($tokens as $pattern) {
		expect(preg_match($pattern, $script, $match, PREG_OFFSET_CAPTURE, $offset))->toBe(1, 'missing ' . $pattern);
		$offset = $match[0][1] + strlen($match[0][0]);
	}

	expect($script)->not->toMatch('/\$\(\s*[\'"]operation[\'"]\s*\)\.value/')
		->and($script)->toMatch('/^\s*toggle_operation\(\);/m');
});

test('the Tree Rule item editor tolerates a stale item id', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/tree_rule_item_edit_probe.php');
	expect($result['warnings'])->toBe([])
		->and($result['previews'])->toBe(0);
});

test('a Graph Rule match item with a malformed or credential field is still refused as SQL injection', function (string $field) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['1', $field, 'graph']);
	expect($result['saved'])->toBe([])
		->and($result['messages'])->toBe(['sql_injection'])
		->and($result['security'])->toHaveCount(1);
})->with(['h.description OR 1', 'h.snmp_community']);
