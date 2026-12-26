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

test('create and update only use Data Source names RRDtool accepts', function (): void {
	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Rrd/DataSourceNames.php');

	expect($result['valid'])->toContain("\nDS:traffic_in:GAUGE:600:0:1000 ")
		->and($result['invalid'])->toBeFalse()
		->and($result['updated'])->toBe(1)
		->and($result['command'])->toContain(" '--template' 'traffic_in:other-ds' '1700000100:5:U'")
		->and($result['rejected'])->toBe(0)
		->and($result['commands'])->toBe(1);
});
