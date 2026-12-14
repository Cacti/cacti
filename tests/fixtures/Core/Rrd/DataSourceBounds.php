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

namespace CactiFixture\Rrd;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require __DIR__ . '/FunctionHarness.php';

load_rrd_functions('rrd_check_path', 'rrd_additional_folders', 'rrd_is_realtime_cache_file', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_valid_ds_name', 'rrdtool_function_create');

$verdict = [];

foreach ([['0', '0.5'], ['0', '1000'], ['0', 'U'], ['5', '1'], ['-1', '0']] as [$minimum, $maximum]) {
	$GLOBALS['probe']['items'][0]['data_source_type_id'] = 2;
	$GLOBALS['probe']['items'][0]['rrd_minimum']         = $minimum;
	$GLOBALS['probe']['items'][0]['rrd_maximum']         = $maximum;

	preg_match('/DS:\S+/', (string) rrdtool_function_create(1, true), $matches);

	$verdict[] = $matches[0];
}

finish($verdict);
