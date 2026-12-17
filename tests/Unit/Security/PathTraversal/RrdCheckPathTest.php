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
 * Unit coverage for rrd_check_path() traversal and NUL rejection. The base
 * argument is left empty so these cases exercise the syntactic checks only,
 * independent of the filesystem.
 */

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

test('rejects a path that could leave the RRD folder', function (string $path) {
	expect(rrd_check_path($path, ''))->toBeFalse();
})->with([
	'parent in the middle'        => ['/rra/../etc/passwd'],
	'parent that stays in folder' => ['/rra/a/../b.rrd'],
	'leading parent'              => ['../rra/x.rrd'],
	'only a parent'               => ['..'],
	'NUL byte'                    => ["/rra/x\x00.rrd"],
	'empty path'                  => [''],
]);

test('allows an ordinary path when no base is enforced', function (string $path) {
	expect(rrd_check_path($path, ''))->toBeTrue();
})->with([
	'absolute' => ['/var/lib/cacti/rra/site/traffic.rrd'],
	'relative' => ['rra/1/2.rrd'],
]);
