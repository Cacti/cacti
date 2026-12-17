<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/network_master_monitor_probe.php';

test('the network master finishes once its workers have ended', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['finished']);
	expect($result['stuck'])->toBeFalse()
		->and($result['finished'])->toBe([]);
});

test('the network master waits for a live worker', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['alive']);
	expect($result['stuck'])->toBeFalse()
		->and($result['checks'])->toBeGreaterThan(3)
		->and($result['finished'])->toBe([]);
});

test('the network master does not wait forever for a worker that died', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['dead']);
	expect($result['stuck'])->toBeFalse()
		->and($result['finished'])->toBe([4242])
		->and($result['logs'])->toHaveCount(1);
});

test('without posix_kill the network master trusts the task table and waits', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['no-posix']);
	expect($result['stuck'])->toBeFalse()
		->and($result['checks'])->toBeGreaterThan(3)
		->and($result['finished'])->toBe([])
		->and($result['logs'])->toBe([]);
});

test('a worker that finishes while the master checks it is not reported as ended without finishing', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['exits']);
	expect($result['stuck'])->toBeFalse()
		->and($result['finished'])->toBe([])
		->and(implode("\n", $result['logs']))->not->toContain('ended without finishing');
});
