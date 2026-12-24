<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 2) . '/fixtures/Core/DuplicateGraphCallersProbe.php';

test('a failed graph template clone is skipped and not cached or linked as id 0', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['gt']);

	expect($result['written'])->toBe([
		['INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (?, ?)', [99, 606]],
	])
		->and($result['logged'])->toHaveCount(2)
		->and($result['logged'][0])->toContain('Failing GT')
		// not cached as a success: the repeated id is attempted again
		->and($result['duped'])->toBe([5, 6, 5]);
});

test('a failed data query graph template clone leaves its snmp_query_graph row alone', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['dq']);

	expect($result['written'])->toHaveCount(1)
		->and($result['written'][0][1])->toBe([606, 'Working graph', 206])
		->and($result['logged'])->toHaveCount(1)
		->and($result['logged'][0])->toContain('Failing GT');
});

test('the clone returns the new device template instead of ending the process', function () use ($probe): void {
	expect(cacti_test_isolated_probe($probe, ['gt'])['returned'])->toBe(99);
});

test('a cloned data query moves only its own graph templates and mappings to one data template clone', function () use ($probe): void {
	$result   = cacti_test_isolated_probe($probe, ['dqdt']);
	$by_table = static fn (string $prefix): array => array_values(array_map(
		static fn (array $call): array => $call[1],
		array_filter($result['executed'], static fn (array $call): bool => str_starts_with($call[0], $prefix))
	));

	expect($result['dt_duped'])->toBe([40])
		// the items of the original graph templates keep their data template
		->and($by_table('UPDATE graph_templates_item'))->toBe([[900, 400, 606], [901, 401, 606], [900, 400, 608], [901, 401, 608]])
		// the copied mappings are repointed, not inserted a second time
		->and($by_table('UPDATE snmp_query_graph_rrd SET'))->toBe([[41, 900, 206, 400], [41, 901, 206, 401], [41, 900, 208, 400], [41, 901, 208, 401]])
		->and($by_table('INSERT INTO snmp_query_graph_rrd'))->toBe([])
		->and($by_table('UPDATE snmp_query_graph_rrd_sv'))->toBe([[41, 206, 40], [41, 208, 40]]);
});

test('a data template that fails to clone is logged and leaves every mapping and item alone', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['dqdtfail']);
	$writes = array_filter($result['executed'], static fn (array $call): bool => preg_match('/^UPDATE (graph_templates_item|snmp_query_graph_rrd)/', $call[0]) === 1);

	expect($result['dt_duped'])->toBe([40])
		->and($writes)->toBe([])
		->and($result['logged'])->toContain("ERROR: Unable to clone Data Template '40'");
});
