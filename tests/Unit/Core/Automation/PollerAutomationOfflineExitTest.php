<?php
/* Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later. */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

$probe = dirname(__DIR__, 3) . '/fixtures/poller_automation_offline_probe.php';

test('an offline remote poller stops automation when the warning is sent', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['open', 'offline']);
	expect($result['continued'])->toBeFalse()
		->and($result['events'])->toBe(['debounce:db_offline', 'log', 'email']);
});

test('an offline remote poller stops automation when the warning is debounced', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['closed', 'offline']);
	expect($result['continued'])->toBeFalse()
		->and($result['events'])->toBe(['debounce:db_offline']);
});

test('an online remote poller switches to the main database and continues', function () use ($probe): void {
	$result = cacti_test_isolated_probe($probe, ['closed', 'online']);
	expect($result['continued'])->toBeTrue()
		->and($result['events'])->toBe(['remote']);
});
