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

load_rrd_functions('rrd_check_path', 'rrd_additional_folders', 'rrd_is_realtime_cache_file', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_function_tune');

$warnings = [];

set_error_handler(static function (int $level, string $message) use (&$warnings) : bool {
	$warnings[] = $message;

	return true;
});

$tune = ['data_source_id' => 1, 'heartbeat' => '700', 'minimum' => '', 'maximum' => '', 'data-source-type' => '', 'data-source-rename' => ''];

// the RRDfile exists only on the proxy
$GLOBALS['probe']['options']['storage_location'] = '1';
rrdtool_function_tune($tune);
$GLOBALS['probe']['options']['storage_location'] = '';

mkdir(dirname($GLOBALS['probe']['path']));
touch($GLOBALS['probe']['path']);
rrdtool_function_tune(['data-source-type' => 2] + $tune);

finish(['warnings' => $warnings, 'commands' => str_replace(CACTI_PATH_RRA, '', $GLOBALS['probe']['commands'])]);
