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

test('each RRD creation caller keeps its own logging, path quoting and maximum defaults', function (string $caller, string $source, string $context, array $no_rra_logs, string $unset_maximum): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCreation/probe.php', [$caller]);
	expect($r['preview'])->toStartWith("rrdtool create $source --start 0")
		->and($r['bounds_logs'])->toHaveCount(2)
		->and($r['bounds_logs'][0][0])->toStartWith("ERROR: Non-numeric rrd_minimum 'invalid'")
		->and(array_column($r['bounds_logs'], 1))->toBe([$context, $context])
		->and($r['no_rra_logs'])->toBe($no_rra_logs)
		->and($r['empty_max'])->toContain("DS:field1:COUNTER:120:10:$unset_maximum ")
		->and($r['bad_name'])->toBeFalse()
		->and($r['bad_name_logs'])->toBe([['ERROR: Invalid Data Source name for local_data_id 1', $context]]);
})->with([
	'poller' => ['poller', "'/rra/site/test.rrd'", 'RRDTOOL', [["ERROR: There are no RRA's assigned to local_data_id: 1.", 'CMDPHP']], '11'],
	'boost'  => ['boost', '/rra/site/test.rrd', 'BOOST', [], 'U'],
]);

test('a null maximum is read as an empty one, without a deprecation notice', function (string $caller): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCreation/probe.php', [$caller]);
	expect($r['null_max'])->toBe($r['empty_max'])
		->and($r['null_notices'])->toBe([]);
})->with(['poller', 'boost']);

test('an unsafe path and a failed create are logged under the caller\'s context', function (): void {
	$r = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/RrdCreation/root_probe.php');
	expect($r['unsafe']['logs'][0][1])->toBe('RRDTOOL')
		->and($r['unsafe_boost']['logs'][0][1])->toBe('BOOST')
		->and($r['failed']['logs'][0])->toBe(['WARNING: RRDCreate failed for create /rra/site/test.rrd', 'POLLER'])
		->and($r['failed_boost']['logs'][0][1])->toBe('BOOST');
});
