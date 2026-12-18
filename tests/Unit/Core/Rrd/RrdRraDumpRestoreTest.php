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

function rrdRraDumpRestore(string $mode) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/RraDumpRestore.php', array($mode));
}

test('an RRA is deleted from an RRDfile through a real RRDtool', function () {
	$result = rrdRraDumpRestore('delete');

	expect($result['result'])->toBeTrue()
		->and($result['rras'])->toBe(array('"AVERAGE"'))
		->and($result['xml'])->toBeFalse();
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool dump and restore');

test('an RRA is cloned with a new consolidation function through a real RRDtool', function () {
	$result = rrdRraDumpRestore('clone');

	expect($result['result'])->toBeTrue()
		->and($result['rras'])->toBe(array('"AVERAGE"', '"MAX"', '"MIN"'))
		->and($result['xml'])->toBeFalse();
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool dump and restore');

test('a restore that RRDtool refuses is reported and leaves no XML behind', function (string $mode) {
	$result = rrdRraDumpRestore($mode);

	expect($result['result'])->toBe(array('err_msg' => 'ERROR: Could not restore RRDfile ' . $result['file']))
		->and($result['changed'])->toBeFalse()
		->and($result['xml'])->toBeFalse();
})->with(array('delete' => 'delete-refused', 'clone' => 'clone-refused'))
	->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool dump');

test('an RRDfile that cannot be written is reported and leaves no XML behind', function (string $mode) {
	$result = rrdRraDumpRestore($mode);

	expect($result['result'])->toBe(array('err_msg' => 'ERROR: RRDfile ' . $result['file'] . ' not writeable'))
		->and($result['changed'])->toBeFalse()
		->and($result['xml'])->toBeFalse();
})->with(array('delete' => 'delete-unwritable', 'clone' => 'clone-unwritable'))
	->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool dump')
	->skip(function_exists('posix_geteuid') && posix_geteuid() === 0, 'root can write a read-only RRDfile');

test('a restore that takes longer than the acknowledgement time limit still succeeds', function () {
	$result = rrdRraDumpRestore('delete-slow');

	expect($result['result'])->toBeTrue()
		->and($result['rras'])->toBe(array('"AVERAGE"'));
})->skip(!getenv('RRDTOOL_BINARY') || !getenv('CACTI_SLOW_TESTS'), 'Set RRDTOOL_BINARY and CACTI_SLOW_TESTS for a restore that runs 33 seconds');

test('archive changes are announced only when the debug switch is on', function (string $mode, string $announcement) {
	$quiet = rrdRraDumpRestore($mode);
	$debug = rrdRraDumpRestore($mode . '-debug');

	expect($quiet['printed'])->toBe('')
		->and($debug['printed'])->toContain($announcement)
		->and($debug['changed'])->toBeFalse();
})->with(array(
	'delete' => array('delete', 'removed from RRD file'),
	'clone'  => array('clone', 'adding to RRD file'),
))->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool dump and restore');
