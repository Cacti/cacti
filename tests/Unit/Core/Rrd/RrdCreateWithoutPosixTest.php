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
 * PHP can lack the posix functions, because the extension is missing or disable_functions names
 * them. Creating an RRDfile must then work, without setting an owner.
 */

/**
 * @return array<string, mixed> The verdict of the fixture
 */
function rrd_create_posix_probe(string $disabled) : array {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Rrd/CreateWithoutPosix.php';

	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d disable_functions=' . escapeshellarg($disabled) . ' ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode('', $output), true, 512, JSON_THROW_ON_ERROR);
}

test('an RRDfile is created without the posix functions and keeps its owner', function (string $path) : void {
	$result = rrd_create_posix_probe('posix_getuid,posix_geteuid');

	expect($result['posix'])->toBeFalse()
		->and($result[$path])->toBe(['result' => '', 'file' => true, 'owner' => []]);
})->with(['poller', 'boost']);

test('root still gives a created RRDfile and its folder to the owner of the RRA folder', function (string $path) : void {
	$owner = ["lchown /$path", "lchgrp /$path", "lchown /$path/ds_1.rrd", "lchgrp /$path/ds_1.rrd"];

	expect(rrd_create_posix_probe('')[$path])->toBe(['result' => '', 'file' => true, 'owner' => $owner]);
})->with(['poller', 'boost'])->skip(!function_exists('posix_getuid'), 'PHP has no posix functions.');
