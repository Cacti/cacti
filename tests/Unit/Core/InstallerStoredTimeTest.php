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

test('the installer formats a whole-second start and end time without an error', function () {
	// The statements beginInstall() runs once the work is done, as they stand in the source
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/installer.php');

	expect(preg_match('/^\t\t\$dateBack = [^\n]+\n\t\t\$dateTime = [^\n]+\n/m', $source, $match))->toBe(1);

	$run = eval('namespace InstallerStoredTime; return function ($backgroundTime, $backgroundDone) {' . $match[0] . ' return [$dateBack->format("Y-m-d H:i:s"), $dateTime->format("Y-m-d H:i:s")]; };');

	expect($run('1764891090', '1764891095'))->toBe(['2025-12-04 23:31:30', '2025-12-04 23:31:35']);
	expect($run('1764891090.25', 1764891095.0))->toBe(['2025-12-04 23:31:30', '2025-12-04 23:31:35']);
});

test('no stored time is parsed outside the helper', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/lib/installer.php');
	$helper = substr($source, strpos($source, 'function install_stored_time('));

	expect(str_replace($helper, '', $source))->not->toContain("createFromFormat('U.u'");
});
