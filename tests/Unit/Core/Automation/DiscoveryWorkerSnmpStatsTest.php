<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/discovery_worker_snmp_stats_probe.php';

test('an SNMP device is counted, matched and added', function (string $scenario, string $summary) use ($probe): void {
	$result = cacti_test_isolated_probe($probe, [$scenario]);
	expect($result['up_counts'])->toBe(1)
		->and($result['snmp_counts'])->toBe(1)
		->and($result['matches'])->toBe(1)
		->and($result['host_adds'])->toBe(1)
		->and($result['found'])->toBe([])
		->and(end($result['logs']))->toContain($summary);
})->with([
	'with a sysName' => ['named', '1 Responded to SNMP, 1 Device Added, 2 Graphs'],
	'with an empty sysName' => ['empty-name', '1 Responded to SNMP, 1 Device Added'],
]);

test('a device that could not be added is not reported as added', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['add-fails']);
	expect($result['host_adds'])->toBe(1)
		->and($result['found'])->toBe(['192.0.2.10'])
		->and(end($result['logs']))->toContain('1 Responded to SNMP, 0 Device Added, 0 Graphs');
});
