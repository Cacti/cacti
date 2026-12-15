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

load_rrd_functions('rrd_check_path', 'rrd_is_realtime_cache_file', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_valid_ds_name', 'rrdtool_function_create', 'rrdtool_function_update');

$verdict = ['valid' => rrdtool_function_create(1, true)];

$GLOBALS['probe']['names'][1] = 'traffic in';
$verdict['invalid']           = rrdtool_function_create(1, true);

$GLOBALS['probe']['names'][1] = 'traffic_in';
mkdir(dirname($GLOBALS['probe']['path']));
touch($GLOBALS['probe']['path']);

\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_update_values', __NAMESPACE__);
$update = static fn (string $name) : int => rrdtool_function_update([$GLOBALS['probe']['path'] => [
	'local_data_id' => 1,
	'times'         => [1700000100 => [$name => '5', 'other-ds' => 'x']]
]]);

$verdict['updated']  = $update('traffic_in');
$verdict['command']  = $GLOBALS['probe']['commands'][0];
$verdict['rejected'] = $update('traffic in');
$verdict['commands'] = count($GLOBALS['probe']['commands']);

finish($verdict);
