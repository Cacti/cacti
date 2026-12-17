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

require_once CACTI_PATH_LIBRARY . '/CactiUnits.php';
require_once CACTI_PATH_LIBRARY . '/boost.php';
require_once CACTI_PATH_LIBRARY . '/utility.php';

beforeEach(function (): void {
	$this->previousLocale  = $GLOBALS['cacti_locale'] ?? null;
	$this->previousCountry = $GLOBALS['cacti_country'] ?? null;

	$GLOBALS['cacti_locale']  = 'en_US';
	$GLOBALS['cacti_country'] = 'US';
});

afterEach(function (): void {
	$GLOBALS['cacti_locale']  = $this->previousLocale;
	$GLOBALS['cacti_country'] = $this->previousCountry;
});

test('formats measurements with explicit units, precision and scale', function (mixed $sample, string $unit, int $precision, string $scale, string $label): void {
	$raw = $sample;

	expect(CactiUnits::format(value: $sample, unit: $unit, precision: $precision, scale: $scale))->toBe($label)
		->and($sample)->toBe($raw);
})->with([
	'zero'             => [0, 'B', 2, 'SI', '0 B'],
	'numeric zero'     => ['0.0', 'bit/s', 2, 'SI', '0 bit/s'],
	'below kilo'       => [999.99, 'B', 2, 'SI', '999.99 B'],
	'exact kilo'       => [1000, 'B', 2, 'SI', '1 kB'],
	'above kilo'       => [1001, 'B/s', 3, 'SI', '1.001 kB/s'],
	'rounded kilo'     => [999.995, 'B', 2, 'SI', '1 kB'],
	'below kibi'       => [1023, 'B', 0, 'IEC', '1,023 B'],
	'exact kibi'       => [1024, 'B', 1, 'IEC', '1 KiB'],
	'above kibi'       => [1025, 'B/s', 5, 'IEC', '1.00098 KiB/s'],
	'rounded mebi'     => [1048575, 'B', 2, 'IEC', '1 MiB'],
	'binary bits'      => [1536, 'bit/s', 1, 'IEC', '1.5 Kibit/s'],
	'storage'          => ['1073741824', 'B', 2, 'IEC', '1 GiB'],
	'decimal rate'     => ['2500000000', 'bit/s', 2, 'SI', '2.5 Gbit/s'],
	'tera'             => [1e12, 'B/s', 0, 'SI', '1 TB/s'],
	'pebi'             => [1125899906842624, 'B', 0, 'IEC', '1 PiB'],
	'exbi'             => [PHP_INT_MAX, 'B', 0, 'IEC', '8 EiB'],
	'yotta'            => [1e24, 'B', 1, 'SI', '1 YB'],
	'prefix ceiling'   => [1e27, 'B', 1, 'SI', '1,000 YB'],
	'negatives'        => [-2500, 'B', 0, 'SI', '-3 kB'],
	'negative zero'    => [-0.001, 'ms', 2, 'SI', '0 ms'],
	'latency'          => [0.125, 'ms', 2, 'SI', '0.13 ms'],
	'seconds'          => [0.000000001, 's', 9, 'SI', '0.000000001 s'],
	'microseconds'     => [1000, 'us', 0, 'SI', '1,000 µs'],
	'percent'          => [99.95, '%', 1, 'SI', '100 %'],
	'over capacity'    => [123.5, '%', 2, 'SI', '123.5 %'],
]);

test('unknown readings stay distinct from zero', function (): void {
	foreach ([null, false, true, '', 'U', 'NaN', '1e400', INF, -INF, NAN, [], new stdClass()] as $value) {
		expect(CactiUnits::format($value, 'B', 2, 'IEC'))->toBe(__('Unknown'));
	}
});

test('rejects invalid display options even for a missing reading', function (string $unit, int $precision, string $scale): void {
	expect(fn () => CactiUnits::format(null, $unit, $precision, $scale))->toThrow(InvalidArgumentException::class);
})->with([['bytes', 0, 'SI'], ['B', -1, 'SI'], ['B', 10, 'SI'], ['B', 2, 'auto'], ['ms', 2, 'IEC'], ['%', 2, 'IEC']]);

test('honors the current Cacti locale on each call', function (): void {
	$GLOBALS['cacti_locale']  = 'de_DE';
	$GLOBALS['cacti_country'] = 'DE';

	expect(CactiUnits::format(2500000000, 'bit/s', 2, 'SI'))->toBe('2,5 Gbit/s')
		->and(CactiUnits::format(1023.5, 'B', 1, 'IEC'))->toBe('1.023,5 B');

	$GLOBALS['cacti_locale'] = 'en-US';

	expect(CactiUnits::format(1023.5, 'B', 1, 'IEC'))->toBe('1,023.5 B');
});

test('legacy callers keep their labels, named arguments and byte conversion', function (): void {
	$output = null;

	expect(boost_file_size_display(file_size: 1536, digits: 2))->toBe('1.5 KBytes')
		->and(utility_get_formatted_bytes(input_value: '2M', wanted_type: 'K', output_value: $output))->toBe(2097152.0)
		->and($output)->toBe('2048K');
});
