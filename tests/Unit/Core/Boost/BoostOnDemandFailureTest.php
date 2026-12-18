<?php
// Copyright (C) 2026 The Cacti Group. Licensed under GPL-2.0-or-later.
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('on-demand Boost stops before later timestamps after a rejected write', function ($scenario, $writes): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', [$scenario]);
	expect($r['result'])->toBe(-1)->and($r['writes'])->toBe($writes)->and($r['deletes'])->toBe(0);
})->with([['first', 1], ['middle', 2], ['ok-substring', 1], ['archive-copy', 0], ['temp-create', 0],
	['tail', 4], ['ack-create', 4], ['ack-insert', 4], ['ack-delete', 4], ['no-path', 0], ['mapping-failure', 0], ['unused-failure', 0], ['unused-all', 0]]);

test('on-demand Boost acknowledges the fetched keys once every write and archive copy succeeds', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', ['archive-ok']);
	expect($r['result'])->toBe(4)->and($r['writes'])->toBe(4)->and($r['deletes'])->toBe(2);
});

test('acknowledging no fetched keys succeeds without a database round trip', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', ['ack-empty']);
	expect($r['result'])->toBe(1)->and($r['writes'])->toBe(0)->and($r['deletes'])->toBe(0);
});

test('on-demand Boost keeps the template aligned across reordered, missing and malformed readings', function (string $scenario): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', [$scenario]);
	expect($r['lookups'])->toBe(1)
		->and($r['result'])->toBe(4)
		->and($r['samples'])->toBe([
			['in:out', '1700000000:0:4'],
			['in:out', '1700000060:2:255'],
			['in:out', '1700000120:U:U'],
			['in:out', '1700000180:U:U'],
		])
		->and($r['logs'])->toContain('WARNING: Invalid output! MULTI DS[1] Encountered [invalid] Expected [x:value y:value]');
})->with(['multi', 'manual']);

test('on-demand Boost omits ungraphed fields from templated samples', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', ['orphan']);
	expect($r['samples'][0])->toBe(['in', '1700000000:0'])
		->and($r['samples'][1])->toBe(['in', '1700000060:2']);
});

test('one input can populate two active RRD fields', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', ['fanout']);
	expect($r['samples'][0])->toBe(['in:out', '1700000000:0:0'])
		->and($r['samples'][1])->toBe(['in:out', '1700000060:2:2']);
});

test('named readings preserve zero and never load a multi-output map for malformed input', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', ['scalar']);
	expect($r['lookups'])->toBe(0)
		->and(array_column($r['samples'], 1))->toBe([
			'1700000000:0', '1700000060:U', '1700000120:U', '1700000180:255',
		])
		->and(array_values(preg_grep('/Invalid output/', $r['logs'])))->toBe([
			'WARNING: Invalid output! MULTI DS[1] Encountered [broken] Expected [a number]',
			'WARNING: Invalid output! MULTI DS[1] Encountered [] Expected [a number]',
		]);
});

test('a named reading printed as a name:value pair keeps its value, as the poller does', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/BoostOnDemandFailureProbe.php', ['named-pair']);
	expect($r['samples'])->toBe([
		['in', '1700000000:42'], ['in', '1700000060:0'], ['in', '1700000120:255'], ['in', '1700000180:U'],
	]);
});
