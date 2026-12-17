<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/discovery_worker_snmp_stats_probe.php';

test('an SNMP device with a sysName is counted, matched and added', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['named']);
	expect($result['up_counts'])->toBe(1)
		->and($result['snmp_counts'])->toBe(1)
		->and($result['matches'])->toBe(1)
		->and($result['host_adds'])->toBe(1)
		->and($result['found'])->toBe([])
		->and(end($result['logs']))->toContain('1 Responded to SNMP, 1 Device Added, 2 Graphs');
});

test('an SNMP device with an empty sysName is counted, matched and added', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['empty-name']);
	expect($result['up_counts'])->toBe(1)
		->and($result['snmp_counts'])->toBe(1)
		->and($result['matches'])->toBe(1)
		->and($result['host_adds'])->toBe(1)
		->and($result['found'])->toBe([])
		->and(end($result['logs']))->toContain('1 Responded to SNMP, 1 Device Added');
});

test('a device that could not be added is not reported as added', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['add-fails']);
	expect($result['host_adds'])->toBe(1)
		->and($result['found'])->toBe(['192.0.2.10'])
		->and(end($result['logs']))->toContain('1 Responded to SNMP, 0 Device Added, 0 Graphs');
});
