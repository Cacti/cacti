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

function rrdDataSourceCompare(string ...$args) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/DataSourceCompare.php', $args);
}

/* The tune lines that rrdtool_cacti_compare() queues for one Data Source. */
function rrdTuneLines(array $result, string $name) : array {
	return array_values(array_filter($result['diff']['tune'] ?? array(), static function ($line) use ($name) {
		return str_contains($line, ' ' . $name . ':') || str_contains($line, ':' . $name . ':');
	}));
}

/* RRDtool 1.7.2 accepts --heartbeat, --minimum and --data-source-type for a COMPUTE Data Source, or a
 * change to COMPUTE, and leaves an RRDfile that rrdtool info can no longer read, so none is queued. */

test('an RRDfile written for the stored definition needs no change', function () {
	$result = rrdDataSourceCompare('GAUGE', 'GAUGE');

	expect($result['warnings'])->toBe(array())
		->and($result['diff'])->toBe(array());
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a COMPUTE Data Source on either side is given no tune line', function (string $file, string $cacti) {
	$result = rrdDataSourceCompare($file, $cacti);

	expect($result['warnings'])->toBe(array())
		->and(rrdTuneLines($result, 'traffic_in'))->toBe(array())
		->and(array_keys($result['diff']['ds']['traffic_in'] ?? array()))->toBe($file === $cacti ? array() : array('type'));
})->with(array(
	'both'         => array('COMPUTE', 'COMPUTE'),
	'in the file'  => array('COMPUTE', 'GAUGE'),
	'in Cacti'     => array('GAUGE', 'COMPUTE'),
))->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('the comparison leaves the RRDfile information it was given as it was', function (string $file, string $cacti) {
	$result = rrdDataSourceCompare($file, $cacti);

	expect($result['after'])->toBe($result['before'] + array('seen' => true));
})->with(array(
	'COMPUTE file' => array('COMPUTE', 'GAUGE'),
	'GAUGE file'   => array('GAUGE', 'COMPUTE'),
))->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('a GAUGE file is still told to change its type to COUNTER', function () {
	$result = rrdDataSourceCompare('GAUGE', 'COUNTER');

	expect(rrdTuneLines($result, 'traffic_in'))->toHaveCount(1)
		->and(rrdTuneLines($result, 'traffic_in')[0])->toEndWith('--data-source-type traffic_in:COUNTER');
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDfile');

test('an RRDfile that RRDtool cannot read gives no information to compare', function () {
	$result = rrdDataSourceCompare('missing-file');

	expect($result['info'])->toBeFalse()
		->and($result['diff'])->toBeNull();
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool');

test('an error reply from the RRDtool proxy is no output, which rrdtool_function_info() treats as a failure', function () {
	expect(rrdDataSourceCompare('proxy-error')['output'])->toBe('');
});

test('a comparison without RRDfile information raises no warning', function () {
	$result = rrdDataSourceCompare('no-info');

	expect($result['warnings'])->toBe(array());
});
