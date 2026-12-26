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

test('RRDtool stores the samples of a hyphenated Data Source that was missing', function () : void {
	$rrdtool = trim((string) shell_exec('command -v rrdtool'));
	$result  = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/NativeMissingDataSource.php', [$rrdtool]);

	expect($result)
		->processed->toBe(2)
		->acknowledged->toBe([1700000100, 1700000700])
		->last->toBe(['traffic_in', 'extra-ds', '1700000700:', '3', '4'])
		->and(implode("\n", $result['log']))->toContain("Data Source 'extra-ds' was missing")
		->not->toContain('ERROR');
})->skip(trim((string) shell_exec('command -v rrdtool')) === '', 'RRDtool is not installed.');
