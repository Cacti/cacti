<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once CACTI_PATH_LIBRARY . '/CactiRRDStatistics.php';

test('ranked percentiles and population deviation agree with existing graph statistics', function (): void {
	$samples = [60 => 4, 120 => -4, 180 => 0, 240 => 2, 300 => -2, 360 => 4];
	$before  = $samples;
	$stats   = CactiRRDStatistics::summarize($samples, 60, 0, 360, [1, 25, 50, 75, 95, 99, 25]);

	expect($stats->minimum)->toBe(-4.0)
		->and($stats->maximum)->toBe(4.0)
		->and($stats->mean)->toEqualWithDelta(0.66666666666667, 1e-12)
		->and($stats->median)->toBe(1.0)
		->and($stats->stddev)->toEqualWithDelta(2.98142396999972, 1e-12)
		->and($stats->percentiles)->toBe([1 => -4.0, 25 => -2.0, 50 => 0.0, 75 => 4.0, 95 => 4.0, 99 => 4.0])
		->and($stats->coverage)->toBe(1.0)
		->and($samples)->toBe($before);

	foreach ($stats->percentiles as $rank => $value) {
		$legacy = cacti_stats_calc(array: $samples, ptile: $rank);
		expect($value)->toBe((float) $legacy['p' . $rank . 'n'])
			->and($stats->stddev)->toBe($legacy['stddev'])
			->and($stats->mean)->toBe($legacy['average']);
	}
});

test('a partial window counts aligned endpoints, explicit unknowns and omitted timestamps separately', function (): void {
	$samples = [60 => -99, 120 => 0, 180 => null, 300 => 1.5, 360 => -2.5, 420 => 99];
	$read    = CactiRRDStatistics::summarize($samples, 60, 61, 360, [50]);

	expect($read->expected)->toBe(5)
		->and($read->observed)->toBe(4)
		->and($read->known)->toBe(3)
		->and($read->coverage)->toBe(0.6)
		->and($read->median)->toBe(0.0)
		->and($read->percentiles)->toBe([50 => 0.0])
		->and(CactiRRDStatistics::summarize($samples, 60, 60, 359)->expected)->toBe(4)
		->and(CactiRRDStatistics::summarize($samples, 60, 60, 359)->minimum)->toBe(0.0)
		->and(CactiRRDStatistics::summarize($samples, 60, 60, 61)->coverage)->toBeNull();
});

test('empty, all-unknown, zero and a single sample have distinct results', function (): void {
	$none    = CactiRRDStatistics::summarize([], null, 1, 120);
	$gap     = CactiRRDStatistics::summarize([], 60, 1, 120);
	$unknown = CactiRRDStatistics::summarize([60 => null, 120 => null], 60, 1, 120);
	$zero    = CactiRRDStatistics::summarize([60 => 0, 120 => 0.0], 60, 1, 120);
	$one     = CactiRRDStatistics::summarize([119 => 3], null, 1, 120, []);

	expect($none->expected)->toBeNull()->and($none->coverage)->toBeNull()
		->and($gap->observed)->toBe(0)->and($gap->coverage)->toBe(0.0)
		->and($unknown->observed)->toBe(2)->and($unknown->known)->toBe(0)
		->and($unknown->coverage)->toBe(0.0)
		->and([$unknown->minimum, $unknown->maximum, $unknown->median, $unknown->mean, $unknown->stddev])->toBe([null, null, null, null, null])
		->and($unknown->percentiles)->toBe([95 => null])
		->and($zero->known)->toBe(2)->and($zero->coverage)->toBe(1.0)
		->and([$zero->minimum, $zero->maximum, $zero->median, $zero->mean, $zero->stddev])->toBe([0.0, 0.0, 0.0, 0.0, 0.0])
		->and($zero->percentiles)->toBe([95 => 0.0])
		->and($one->expected)->toBeNull()->and($one->median)->toBe(3.0)
		->and($one->percentiles)->toBe([])->and($one->stddev)->toBe(0.0);
});

test('separate traffic spikes put the combined p95 above both individual p95 values', function (): void {
	$a     = $b = array_fill(1, 20, 0);
	$a[1]  = 100;
	$b[20] = 50;
	$sum   = CactiRRDStatistics::summarizeSum([
		['samples' => $a, 'step' => 1],
		['samples' => array_reverse($b, true), 'step' => 1],
	], 0, 20);

	expect(CactiRRDStatistics::summarize($a, 1, 0, 20)->percentiles[95])->toBe(0.0)
		->and(CactiRRDStatistics::summarize($b, 1, 0, 20)->percentiles[95])->toBe(0.0)
		->and($sum->percentiles[95])->toBe(50.0)
		->and($sum->mean)->toBe(7.5)
		->and($sum->known)->toBe(20);
});

test('a timestamp sum requires every row and propagates unknowns through subsequent series', function (): void {
	$sum = CactiRRDStatistics::summarizeSum([
		['samples' => [60 => 1, 120 => 1, 180 => null, 240 => 3, 360 => 5], 'step' => 60],
		['samples' => [120 => -4, 180 => 2, 240 => null, 300 => 7, 360 => 6], 'step' => 60],
		['samples' => [120 => 3, 180 => 2, 240 => 1, 300 => 2, 360 => 3, 420 => 1], 'step' => 60],
	], 60, 360);

	expect($sum->expected)->toBe(5)->and($sum->observed)->toBe(4)
		->and($sum->known)->toBe(2)->and($sum->coverage)->toBe(0.4)
		->and($sum->minimum)->toBe(0.0)->and($sum->maximum)->toBe(14.0);

	$empty = CactiRRDStatistics::summarizeSum([
		['samples' => [1 => 2], 'step' => 1],
		['samples' => [2 => 3], 'step' => 1],
	], 0, PHP_INT_MAX);

	expect($empty->observed)->toBe(0)->and($empty->expected)->toBe(PHP_INT_MAX);
});

test('window, timestamp and numeric validation rejects invalid input', function (): void {
	foreach ([
		[[], 60, -1, 1], [[], 60, 1, 1], [[], 60, 2, 1], [[], 0, 1, 2], [[], -1, 1, 2],
		[[1 => 2, 2 => 3], null, 1, 2], [['no' => 3], 1, 1, 2], [[-1 => 3], 1, 1, 2],
		[[61 => 2], 60, 1, 120], [[], 1, 1, 2, [0]], [[], 1, 1, 2, [100]], [[], 1, 1, 2, ['95']],
		[[], 1, 1, 2, range(1, 100)],
	] as $args) {
		expect(fn () => CactiRRDStatistics::summarize(...$args))->toThrow(InvalidArgumentException::class);
	}

	foreach (['0', 'U', false, true, INF, -INF, NAN, []] as $bad) {
		expect(fn () => CactiRRDStatistics::summarize([60 => $bad], 60, 1, 120))->toThrow(InvalidArgumentException::class);
	}

	$source = ['step' => 60, 'samples' => [60 => 1]];

	foreach ([null, [], ['samples'                        => []], ['step' => null, 'samples' => []],
		['step' => 0, 'samples' => []], ['step'              => 300, 'samples' => [300 => 2]],
		['step' => 60, 'samples' => [120 => false]], ['step' => 60, 'samples' => [61 => 4]]] as $bad) {
		expect(fn () => CactiRRDStatistics::summarizeSum([$source, $bad], 1, 120))->toThrow(InvalidArgumentException::class);
	}

	expect(fn () => CactiRRDStatistics::summarizeSum([$source], 1, 120))->toThrow(InvalidArgumentException::class);
});

test('large windows stay sparse and out-of-range arithmetic and input sizes are rejected', function (): void {
	$large = ['step' => 1, 'samples' => array_fill(1, 100000, 7)];
	$huge  = ['step' => 1, 'samples' => [1 => PHP_FLOAT_MAX]];
	$read  = CactiRRDStatistics::summarize($large['samples'], 1, 0, PHP_INT_MAX, range(1, 99));

	expect($read->known)->toBe(100000)->and($read->percentiles[99])->toBe(7.0)
		->and(fn () => CactiRRDStatistics::summarize($large['samples'] + [100001 => 0], 1, 0, 120))->toThrow(LengthException::class)
		->and(fn () => CactiRRDStatistics::summarizeSum([$large, $huge], 0, 120))->toThrow(LengthException::class)
		->and(fn () => CactiRRDStatistics::summarizeSum(array_fill(0, 129, $huge), 0, 1))->toThrow(LengthException::class)
		->and(fn () => CactiRRDStatistics::summarizeSum([$huge, $huge], 0, 1))->toThrow(OverflowException::class)
		->and(fn () => CactiRRDStatistics::summarize([1 => PHP_FLOAT_MAX, 2 => -PHP_FLOAT_MAX], 1, 0, 2))->toThrow(OverflowException::class);
});
