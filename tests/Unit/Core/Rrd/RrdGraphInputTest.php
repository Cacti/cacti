<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/


require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function rrdGraphInput(string ...$args) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/GraphInputs.php', $args);
}

/* The VRULE of the graph command, with a time of day replaced by the hour and minute it stands for. */
function rrdVruleAt(array $result) : string {
	$items = array_values(preg_grep('/^VRULE:/', $result['items'] ?? array()));

	return $items === array() ? '' : preg_replace_callback('/^VRULE:(\d+)/', static function ($match) {
		return 'VRULE:' . date('H:i', (int) $match[1]);
	}, $items[0]);
}

test('a VRULE time that is not hours and minutes is left out of the graph', function (string $value) {
	$result = rrdGraphInput('graph', $value);

	expect($result['threw'])->toBeNull()
		->and($result['warnings'])->toBe(array())
		->and(rrdVruleAt($result))->toBe('');
})->with(array('letters' => 'ab:cd', 'missing minutes' => '12:', 'missing hours' => ':30', 'colons only' => '::', 'hexadecimal' => '0x1:30'))
	->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a VRULE time the graph drew before is drawn at the same time', function (string $value, string $at) {
	$result = rrdGraphInput('graph', $value);

	expect($result['threw'])->toBeNull()
		->and(rrdVruleAt($result))->toBe('VRULE:' . $at . "#0000FF'FF':'Mark'");
})->with(array(
	'time of day' => array('9:30', '09:30'),
	'padded'      => array(' 08:00 ', '08:00'),
	'seconds'     => array('1:2:3', '01:02'),
	'plus'        => array('+1:30', '01:30'),
))->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a relative VRULE time is drawn that far before now', function () {
	$before = time();
	$result = rrdGraphInput('graph', '-1:30');
	$after  = time();
	$items  = array_values(preg_grep('/^VRULE:/', $result['items']));

	expect($items)->toHaveCount(1);

	$at = (int) substr($items[0], 6);

	expect($at)->toBeGreaterThanOrEqual($before - 5400)
		->and($at)->toBeLessThanOrEqual($after - 5400);
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a percent sign in GPRINT text is escaped once', function () {
	$result = rrdGraphInput('graph', '9:30');

	expect(array_values(preg_grep('/^GPRINT:/', $result['items'])))->toBe(array("GPRINT:a:AVERAGE:'100%% of%8.2lf %s'"));
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a GPRINT item is still passed to RRDtool when the legend is off', function () {
	$result = rrdGraphInput('graph', '9:30', 'nolegend');

	expect($result['warnings'])->toBe(array())
		->and(array_values(preg_grep('/^GPRINT:/', $result['items'])))->toBe(array("GPRINT:a:AVERAGE:'%8.2lf %s'"));
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a requested image format overrides the stored one', function (string $format, string $imgformat) {
	$result = rrdGraphInput('graph', '9:30', 'legend', $format);

	expect($result['items'][0])->toBe('--imgformat=' . $imgformat);
})->with(array(
	'svg'  => array('svg+xml', 'SVG'),
	'png'  => array('png', 'PNG'),
	'none' => array('', 'PNG'),
))->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('business hours are left out when a configured time is not HH:MM', function (string $start, string $end) {
	$result = rrdGraphInput('business-hours', $start, $end);

	expect($result['warnings'])->toBe(array())
		->and($result['unchanged'])->toBeTrue();
})->with(array(
	'both empty' => array('', ''),
	'start text' => array('nine', '17:00'),
	'end empty'  => array('9:00', ''),
));

test('valid business hours are still drawn', function () {
	$result = rrdGraphInput('business-hours', '9:00', '17:00');

	expect($result['warnings'])->toBe(array())
		->and($result['drawn'])->toBeTrue();
});

test('a Data Source without a row takes the default interface speed without warnings', function () {
	$result = rrdGraphInput('interface-speed');

	expect($result['warnings'])->toBe(array())
		->and($result['queries'])->toBe(array(array(0, 0, ''), array(0, 0, '')))
		->and($result['speed'])->toBe('10000000000000');
});

test('the interface speed of a Data Source row comes from its SNMP cache', function () {
	$result = rrdGraphInput('interface-speed', 'row');

	expect($result['speed'])->toBe(1000000000)
		->and($result['queries'])->toBe(array(array(3, 4, '7'), array(3, 4, '7')))
		->and($result['warnings'])->toBe(array());
});

test('an empty proxy port fails the connection instead of raising a type error', function () {
	$result = rrdGraphInput('proxy-port');

	expect($result['threw'])->toBeNull()
		->and($result['socket'])->toBeFalse();
});

test('a missing file outside the RRA folder is reported as a custom location', function () {
	expect(rrdGraphInput('parse-error', 'custom')['message'])->toContain('(RRA Folder: (Custom))');
});

test('a missing file inside the RRA folder is reported with its folder', function () {
	expect(rrdGraphInput('parse-error', 'rra')['message'])->toContain('(RRA Folder: sub)');
});

test('a heartbeat is tuned through the real RRDtool', function () {
	$result = rrdGraphInput('tune');

	expect($result['threw'])->toBeNull()
		->and($result['heartbeat'])->toBe(array('ds[traffic_in].minimal_heartbeat = 1200'))
		->and($result['warnings'])->toBe(array());
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool tune');

test('a tune whose shell cannot start leaves the RRDfile alone without an error', function () {
	$result = rrdGraphInput('tune', 'popen-fails');

	expect($result['threw'])->toBeNull()
		->and($result['heartbeat'])->toBe(array('ds[traffic_in].minimal_heartbeat = 600'));
})->skip(!getenv('RRDTOOL_BINARY') || !function_exists('posix_setrlimit') || !is_dir('/proc/self/fd'), 'Needs RRDTOOL_BINARY, posix_setrlimit() and /proc');
