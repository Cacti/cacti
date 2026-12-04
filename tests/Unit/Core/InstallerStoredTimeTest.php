<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/*
 * The installer stores microtime(true) in settings and reads it back as a
 * string.  A time on a whole second is stored without a decimal point, which
 * DateTime::createFromFormat('U.u') rejects (issue#9163).
 */

require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

beforeAll(function () {
	if (!function_exists('InstallerStoredTime\install_stored_time')) {
		cacti_fixture_source_function(dirname(__DIR__, 3) . '/lib/installer.php', 'install_stored_time', 'InstallerStoredTime');
	}
});

test('a stored installer time is read whatever its fractional part', function ($stored, string $expected) {
	$time = InstallerStoredTime\install_stored_time($stored);

	expect($time)->toBeInstanceOf(DateTime::class);
	expect($time->format('U.u'))->toBe($expected);
})->with([
	'whole second, as a string' => ['1764891090', '1764891090.000000'],
	'whole second, as a float'  => [1764891090.0, '1764891090.000000'],
	'four decimals'             => ['1764891090.1234', '1764891090.123400'],
	'six decimals'              => ['1764891090.123456', '1764891090.123456'],
	'one decimal'               => ['1764891090.5', '1764891090.500000'],
]);

test('a stored installer time that is not a time falls back to now', function ($stored) {
	$before = time();
	$time   = InstallerStoredTime\install_stored_time($stored);

	expect($time)->toBeInstanceOf(DateTime::class);
	expect((int) $time->format('U'))->toBeGreaterThanOrEqual($before);
})->with([
	'empty'    => [''],
	'false'    => [false],
	'the flag' => ['-b'],
	'negative' => ['-5'],
]);

test('the installer parses every stored time through the helper', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/installer.php');

	expect(substr_count($source, "createFromFormat('U.u'"))->toBe(1);
	expect(substr_count($source, 'install_stored_time('))->toBe(6);
});
