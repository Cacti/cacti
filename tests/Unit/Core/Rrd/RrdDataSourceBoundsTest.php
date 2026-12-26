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

test('a fractional maximum is kept and only an invalid range is corrected', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/Rrd/DataSourceBounds.php');

	expect($result)->toBe([
		'DS:traffic_in:COUNTER:600:0:0.5',
		'DS:traffic_in:COUNTER:600:0:1000',
		'DS:traffic_in:COUNTER:600:0:U',
		'DS:traffic_in:COUNTER:600:5:6',
		'DS:traffic_in:COUNTER:600:-1:0'
	]);
});
