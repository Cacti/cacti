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

/*
 * An update must not be sent to an RRDfile that could not be created, and a timestamp without
 * samples must not stop the samples after it. Only samples RRDtool stored are acknowledged, because
 * the poller deletes those from its queue.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () : void {
	$GLOBALS['rrd_update_guards'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/UpdateGuards.php');
});

afterAll(function () : void {
	unset($GLOBALS['rrd_update_guards']);
});

test('an update sends and acknowledges only what the RRDfile can store', function (string $case, int $processed, array $commands, array $acknowledged) : void {
	expect($GLOBALS['rrd_update_guards'][$case])
		->processed->toBe($processed)
		->commands->toBe($commands)
		->acknowledged->toBe($acknowledged);
})->with([
	'a refused create skips its file and keeps its samples' => [
		'refused', 1,
		['update present.rrd traffic_in 1700000100:3'],
		['present.rrd' => [1700000100]]
	],
	'a create RRDtool rejects skips its file and keeps its samples' => [
		'rejected', 1,
		['create missing.rrd', 'update present.rrd traffic_in 1700000100:3'],
		['present.rrd' => [1700000100]]
	],
	'a successful create is followed by every sample' => [
		'created', 3,
		['create missing.rrd', 'update missing.rrd traffic_in 1700000100:1', 'update missing.rrd traffic_in 1700000400:2', 'update present.rrd traffic_in 1700000100:3'],
		['missing.rrd' => [1700000100, 1700000400], 'present.rrd' => [1700000100]]
	],
	'an RRDfile that create finds in place is updated' => [
		'raced', 3,
		['update missing.rrd traffic_in 1700000100:1', 'update missing.rrd traffic_in 1700000400:2', 'update present.rrd traffic_in 1700000100:3'],
		['missing.rrd' => [1700000100, 1700000400], 'present.rrd' => [1700000100]]
	],
	'a timestamp without samples is passed over' => [
		'gap', 1,
		['update present.rrd traffic_in 1700000400:2'],
		['present.rrd' => [1700000400]]
	],
	'timestamps without any samples send nothing' => ['empty', 0, [], []],
	'a rejected sample stops its file'            => ['stopped', 0, ['update present.rrd traffic_in 1700000100:1'], []]
]);

test('the first Boost flush stores its samples in the RRDfile it creates', function () : void {
	expect($GLOBALS['rrd_update_guards']['boost']['created'])->toBe([
		'result'   => 'OK',
		'commands' => ['create boost.rrd', 'update boost.rrd traffic_in 1700000100:1 1700000400:2']
	]);
});

test('Boost reports a command RRDtool rejects, so that its callers keep the samples', function (string $case, array $commands) : void {
	expect($GLOBALS['rrd_update_guards']['boost'][$case])
		->result->toStartWith('ERROR')
		->commands->toBe($commands);
})->with([
	'create' => ['rejected create', ['create boost.rrd']],
	'update' => ['rejected update', ['create boost.rrd', 'update boost.rrd traffic_in 1700000100:1 1700000400:2']]
]);

test('Boost lets the samples of a removed Data Source go', function () : void {
	expect($GLOBALS['rrd_update_guards']['boost']['removed'])->toBe(['result' => 'OK', 'commands' => []]);
});

test('a refused create is logged once and not as a failed update', function () : void {
	expect($GLOBALS['rrd_update_guards']['refused']['log'])->toHaveCount(1)
		->each->toContain('Invalid Data Source name for local_data_id 1');
});
