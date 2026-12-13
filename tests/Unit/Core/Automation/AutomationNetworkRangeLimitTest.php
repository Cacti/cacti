<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('automation networks larger than the address limit are refused and never primed', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AutomationNetworkRangeLimit.php');

	expect($result['save_16'])->toBe(7)
		->and($result['save_15'])->toBeFalse()
		->and($result['save_message'])->toContain('131070')
		->and($result['save_message'])->toContain('65536')
		->and($result['save_sum'])->toBeFalse()
		->and($result['saved'])->toBe([65534])
		->and($result['prime_over'])->toBeFalse()
		->and($result['prime_over_rows'])->toBe(0);
});

test('automation priming skips ignored addresses, batches inserts and reports failures', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AutomationNetworkRangeLimit.php');

	expect($result['prime_ignore'])->toBeTrue()
		->and($result['prime_ignore_rows'])->toBe(['192.168.1.1', '192.168.1.3', '192.168.1.4', '192.168.1.6'])
		->and($result['prime_batches'])->toBeTrue()
		->and($result['prime_batch_rows'])->toBe(1022)
		->and($result['prime_batch_unique'])->toBe(1022)
		->and($result['prime_skip'])->toBeTrue()
		->and($result['prime_skip_rows'])->toBe([])
		->and($result['prime_fail'])->toBeFalse()
		->and($result['logs'])->toBe(2)
		->and($result['prime_batch_fail'])->toBeFalse()
		->and($result['prime_batch_fail_logs'])->toBe(1);
});

test('automation priming keeps one row per address when ranges overlap', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AutomationNetworkRangeLimit.php');

	expect($result['prime_overlap'])->toBeTrue()
		->and($result['prime_overlap_rows'])->toBe(['192.168.2.1', '192.168.2.2', '192.168.2.3', '192.168.2.4', '192.168.2.5', '192.168.2.6'])
		->and($result['prime_shared'])->toBeTrue()
		->and($result['prime_shared_rows'])->toBe(['192.168.3.1']);
});

test('the address limit setting, claim index upgrade and poller cleanup hold at their entry points', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AutomationRangeLimitEntryPoints.php');

	expect($result['passed'])->toBe(10);
});
