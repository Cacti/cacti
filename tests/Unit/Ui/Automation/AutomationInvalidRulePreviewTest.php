<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

/*
 * The matching objects lists on the Graph and Tree Rule pages show that a
 * rule's items do not form a valid condition, instead of running its broken
 * SQL. The Tree item list labels only an unknown header field as an attempted
 * SQL injection; an empty field selects NULL.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/Core/AutomationMatchingDisplayProbe.php';

test('the matching lists show an error and neither build nor run the filter of a rule ending in AND', function (string $list) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['invalid']);

	expect($result[$list]['html'])->toContain('This rule\'s items do not form a valid condition, so the rule matches nothing.')
		/* only the filter form's own Device Template list */
		->and($result[$list]['sql'])->each->toMatch('/^select id,name from host_template order by name$/i')
		->and($result['messages'])->toBe([]);
})->with(['hosts', 'graphs', 'trees']);

test('the Tree item list selects NULL for an empty header field without an injection warning', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['tree_fields']);

	expect($result['empty']['sql'])->toContain('NULL AS source')
		->and($result['empty']['sql'])->not->toContain('SQL Injection')
		->and($result['empty']['messages'])->toBe([])
		->and($result['valid']['sql'])->toContain('ht.name AS source')
		->and($result['valid']['messages'])->toBe([]);
});

test('the Tree item list still flags an unknown header field', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['tree_fields']);

	expect($result['unknown']['sql'])->toContain('"SQL Injection" AS source')
		->and($result['unknown']['messages'])->toContain('sql_injection');
});
