<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * Tests for the variance column expression in spikekill::outputStatistics()
 * (lib/spikekill.php).
 *
 * The old expression was:
 *   ($ds['variance'] != 'N/A' ? round($ds['stddev'] ^ 2, 2) : 'N/A')
 * Two bugs: '^' is bitwise XOR, not exponentiation, so it never computed
 * stddev squared; and the guard checked $ds['variance'], a key that is
 * never populated, so the XOR ran even when stddev was the string 'N/A'
 * -- 'N/A' ^ 2 throws a TypeError on PHP 8 (string ^ int is unsupported).
 *
 * The fix uses '**' for exponentiation and guards on $ds['stddev'] itself:
 *   ($ds['stddev'] != 'N/A' ? round($ds['stddev'] ** 2, 2) : 'N/A')
 *
 * The variance column is read from the table outputStatistics() prints for a
 * given stddev, by calling the method through reflection.
 */

require_once __DIR__ . '/../../../../lib/spikekill.php';

/**
 * Run the private outputStatistics() for one data source and return the text
 * rows it printed, header first.
 */
function spikekill_statistics_lines(mixed $stddev) : array {
	$spikekill = (new ReflectionClass(spikekill::class))->newInstanceWithoutConstructor();
	$set       = static function (string $property, mixed $value) use ($spikekill): void {
		$reflection = new ReflectionProperty(spikekill::class, $property);
		$reflection->setValue($spikekill, $value);
	};

	$set('html', false);
	$set('rra_pdp', [1]);
	$set('ds_name', ['traffic_in']);
	$set('rra_cf', ['AVERAGE']);

	$statistics = [[[
		'totalsamples'    => 10,
		'numsamples'      => 9,
		'average'         => 5,
		'stddev'          => $stddev,
		'max_value'       => 12,
		'min_value'       => 1,
		'max_cutoff'      => 8,
		'min_cutoff'      => 2,
		'stddev_killed'   => 1,
		'outwind_samples' => 4,
		'outwind_killed'  => 2,
	]]];
	$method = new ReflectionMethod(spikekill::class, 'outputStatistics');
	$method->invoke($spikekill, $statistics);

	return array_values(array_filter(explode("\n", $spikekill->get_output()), static fn (string $line): bool => trim($line) !== ''));
}

/**
 * The Variance cell of the data row printed for a stddev.
 */
$variance_of = function (mixed $stddev) : string {
	$lines  = spikekill_statistics_lines($stddev);
	$header = preg_split('/\s+/', trim($lines[0]));
	$row    = preg_split('/\s+/', trim($lines[2]));

	// the Size cell prints as two words ('0 secs'), so the row has one more token
	return $row[array_search('Variance', $header, true) + 1];
};

test('variance is stddev squared, not stddev XOR 2', function () use ($variance_of) {
	expect($variance_of(3))->toBe('9');
	expect($variance_of(4))->toBe('16');

	// The pre-fix '^' operator gave 3 ^ 2 === 1, nowhere near 9.
	expect($variance_of(3))->not->toBe('1');
});

test('variance is N/A when stddev is N/A, without throwing', function () use ($variance_of) {
	expect($variance_of('N/A'))->toBe('N/A');
});

test('outputStatistics renders variance in its own aligned column', function () {
	$lines = spikekill_statistics_lines(3);

	expect($lines)->toHaveCount(3)
		->and(preg_split('/\s+/', trim($lines[0])))->toBe([
			'Size', 'DS', 'CF', 'Samples', 'NonNan', 'Avg', 'StdDev', 'Variance',
			'MaxValue', 'MinValue', 'MaxStdDev', 'MinStdDev', 'StdKilled', 'WindSamples', 'WindKilled',
		])
		->and(preg_split('/\s+/', trim($lines[2])))->toBe([
			'0', 'secs', 'traffic_in', 'AVERAGE', '10', '9', '5', '3', '9', '12', '1', '8', '2', '1', '4', '2',
		]);
});
