<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('audit upgrades call one plugin callback and prefer the alternate when present', function ($scenario, $called) {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/DatabaseMaintenance.php', [$scenario]))->toBe([$called]);
})->with([['upgrade-standard', 'standard'], ['upgrade-both', 'alternate'], ['upgrade-contract', 'contract 1.0 2.0']]);

test('a plugin upgrade step that fails is logged and does not end the audit', function ($scenario, $events, $warning) {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/DatabaseMaintenance.php', [$scenario]))
		->toBe([...$events, 'WARNING: The upgrade function of Plugin demo ' . $warning]);
})->with([
	['upgrade-contract-refused', ['contract 1.0 2.0'], 'reported a failure.'],
	['upgrade-throws', [], 'stopped with an error: broken step'],
	['upgrade-unknown', [], 'must take no arguments or the old and new versions.'],
]);

test('repair uses live metadata only for dynamic conversion of eligible base tables', function ($scenario) {
	$events = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/DatabaseMaintenance.php', [$scenario]);

	expect(array_values(preg_grep('/^ALTER/', $events)))->toBe($scenario === 'dynamic' ? ['ALTER TABLE `host` ROW_FORMAT=DYNAMIC'] : [])
		->and(preg_grep('/^REPAIR/', $events))->toHaveCount(4)
		->and(array_keys($events, 'metadata', true))->toHaveCount($scenario === 'plain' ? 0 : 1);
})->with(['dynamic', 'plain', 'unavailable', 'no-result']);
