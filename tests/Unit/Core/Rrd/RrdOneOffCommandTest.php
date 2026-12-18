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

function rrdOneOffCommand(string ...$args) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/OneOffCommands.php', $args);
}

/* A one-off RRDtool command whose output the caller discards still has to end: RRDtool is allowed to finish
 * writing, then its pipes are closed and its process is reaped when the call returns, even though RRDtool has
 * more output than a pipe buffer holds. */

test('discarded one-off commands finish and leave no descriptor or child process behind', function () {
	$result = rrdOneOffCommand('discard', '25');

	expect($result['results'])->toBe(array(null))
		->and($result['statuses'])->toBe(array('0'))
		->and($result['descriptors'])->toBe(0)
		->and($result['children'])->toBe(0);
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool commands');

test('a command whose dead pipe cannot be replaced fails without an error', function () {
	$result = rrdOneOffCommand('restart-failure');

	expect($result['result'])->toBeFalse()
		->and(substr_count($result['log'], 'RRDtool could not be restarted'))->toBe(1);
})->skip(!function_exists('posix_setrlimit') || !is_dir('/proc/self/fd'), 'Needs posix_setrlimit() and /proc');

test('a command fails once RRDtool has been restarted too often, and the last restart is closed', function () {
	$result = rrdOneOffCommand('restart-exhausted');

	expect($result['result'])->toBeFalse()
		->and($result['starts'])->toBe(6)
		->and(substr_count($result['log'], 'RRDtool Restart Attempts Exceeded'))->toBe(1)
		->and($result['descriptors'])->toBe(0)
		->and($result['children'])->toBe(0);
})->skip(!is_dir('/proc/self/fd'), 'Needs /proc');
