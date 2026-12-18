<?php
// Copyright (C) 2026 The Cacti Group. GPL-2.0-or-later.
require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('RRD creation preserves caller defaults and looks up query metadata once per file', function (string $caller, string $maximum): void {
	$r       = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCreation/probe.php', [$caller]);
	$context = strtoupper($caller);
	expect($r['existing'])->toBe(-1)
		->and($r['missing'])->toBeFalse()
		->and($r['plain_reads'])->toBe(0)
		->and($r['reads'])->toBe(1)
		->and($r['preview'])->toContain("DS:field1:GAUGE:120:10:$maximum")
		->and($r['commands'])->toHaveCount(4)
		->and($r['commands'][0])->toBe(["file_exists '/rra/site/test.rrd'", true, 'pipe', 'POLLER'])
		->and($r['commands'][1])->toBe(["is_dir '/rra/site'", true, 'pipe', $context])
		->and($r['commands'][2])->toBe(["mkdir '/rra/site'", true, 'pipe', $context])
		->and(array_slice($r['commands'][3], 1))->toBe([$caller === 'poller', 'pipe', $context])
		->and($r['commands'][3][0])->toContain("create '/rra/site/test.rrd'", 'DS:field2:COUNTER:120:U:1000', 'DS:field3:COUNTER:120:U:1000', 'RRA:AVERAGE:0.5:1:100');
})->with([['poller', 'U'], ['boost', '11']]);

test('an unsafe path and a failed create are logged under the caller\'s context', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCreation/root_probe.php');
	expect($r['unsafe']['logs'][0][1])->toBe('RRDTOOL')
		->and($r['unsafe_boost']['logs'][0][1])->toBe('BOOST')
		->and($r['failed']['logs'][0])->toBe(['WARNING: RRDCreate failed for create /rra/site/test.rrd', 'POLLER'])
		->and($r['failed_boost']['logs'][0][1])->toBe('BOOST');
});
