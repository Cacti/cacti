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
