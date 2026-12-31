<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

/*
 * automation_rule_items_valid() must accept exactly the item sequences whose
 * build_rule_item_filter() output runs as a WHERE clause. Every case below is
 * rendered by the real build_rule_item_filter() and run on SQLite through the
 * probe, and the verdict has to agree with SQLite.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/rule_item_filter_sql_probe.php';

$items = static function (array ...$specs): array {
	return array_map(static fn (array $spec): array => ['operation' => $spec[0], 'field' => $spec[1] ?? '',
		'operator' => AUTOMATION_OP_CONTAINS, 'pattern' => 'e'], $specs);
};

$n = AUTOMATION_OPER_NULL;
$and = AUTOMATION_OPER_AND;
$or = AUTOMATION_OPER_OR;
$open = AUTOMATION_OPER_LEFT_BRACKET;
$close = AUTOMATION_OPER_RIGHT_BRACKET;

test('a well-formed rule is accepted and its filter runs', function (array $rule) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [json_encode($rule)]);

	expect($result['error'])->toBe('')
		->and($result['valid'])->toBeTrue();
})->with([
	'one condition' => [$items([$n, 'ifName'])],
	'a AND b' => [$items([$n, 'ifName'], [$and, 'ifAlias'])],
	'a OR b' => [$items([$n, 'ifName'], [$or, 'ifAlias'])],
	'( a ) AND ( b ) with a field-less AND' => [$items([$open, 'ifName'], [$close], [$and], [$open, 'ifAlias'], [$close])],
	'a AND ( b OR c )' => [$items([$n, 'ifName'], [$and], [$open, 'ifAlias'], [$or, 'ifName'], [$close])],
	'( ( a ) ) from field-less brackets' => [$items([$open], [$open, 'ifName'], [$close], [$close])],
	'field-less AND then a condition without an operation' => [$items([$n, 'ifName'], [$and], [$n, 'ifAlias'])],
	'a field on a closing bracket is ignored' => [$items([$open, 'ifName'], [$close, 'ifAlias'])],
	'a field-less item without an operation adds nothing' => [$items([$n, 'ifName'], [$n])],
]);

test('a malformed rule is rejected, and its filter fails', function (array $rule) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [json_encode($rule)]);

	expect($result['error'])->not->toBe('')
		->and($result['valid'])->toBeFalse();
})->with([
	'trailing field-less AND' => [$items([$n, 'ifName'], [$and])],
	'trailing field-less OR inside brackets' => [$items([$open, 'ifName'], [$or], [$close])],
	'leading AND with a field' => [$items([$and, 'ifName'])],
	'leading field-less OR' => [$items([$or], [$n, 'ifName'])],
	'field-less AND followed by a closing bracket' => [$items([$open, 'ifName'], [$and], [$close])],
	'field-less AND followed by AND with a field' => [$items([$n, 'ifName'], [$and], [$and, 'ifAlias'])],
	'two conditions with no operator' => [$items([$n, 'ifName'], [$n, 'ifAlias'])],
	'opening bracket after a condition' => [$items([$n, 'ifName'], [$open, 'ifAlias'], [$close])],
	'unclosed bracket' => [$items([$open, 'ifName'])],
	'closing bracket without an opening one' => [$items([$n, 'ifName'], [$close])],
	'closing bracket before the opening one' => [$items([$n, 'ifName'], [$close], [$open, 'ifAlias'])],
	/* inside a caller's "AND ( ... )" this one runs, but its OR escapes the caller's other conditions */
	'c ) OR ( c, which closes the caller\'s bracket' => [$items([$n, 'ifName'], [$close], [$or], [$open, 'ifAlias'])],
	'empty group' => [$items([$n, 'ifName'], [$and], [$open], [$close])],
	'dangling opening bracket' => [$items([$n, 'ifName'], [$and], [$open])],
	'only a field-less item' => [$items([$n])],
]);

test('the validator agrees with SQLite on every rule of up to five items', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['exhaustive', '5']);

	expect($result['mismatches'])->toBe([])
		->and($result['checked'])->toBe(111110)
		->and($result['accepted'])->toBe(979);
});

/*
 * A rule without items renders no filter at all; its callers already decide
 * what that means (no device matches, or every data query row does). An
 * operation outside AUTOMATION_OPER_* is not a rule a form can save.
 */
test('a rule without items is valid and an unknown operation is not', function () use ($probe, $items): void {
	expect(cacti_test_isolated_probe($probe, [json_encode([])])['valid'])->toBeTrue()
		->and(cacti_test_isolated_probe($probe, [json_encode($items([7, 'ifName']))])['valid'])->toBeFalse()
		->and(cacti_test_isolated_probe($probe, [json_encode($items(['x', 'ifName']))])['valid'])->toBeFalse();
});
