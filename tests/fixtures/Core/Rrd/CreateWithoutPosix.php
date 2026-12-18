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

load_rrd_functions('rrd_check_path', 'rrd_is_realtime_cache_file', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_valid_ds_name', 'rrdtool_function_create', 'rrdtool_create_file');
\cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/boost.php', 'boost_rrdtool_function_create', __NAMESPACE__);

$GLOBALS['probe']['options']['extended_paths'] = 'on';
$GLOBALS['probe']['execute']                   = static function () : string {
	touch($GLOBALS['probe']['path']);

	return '';
};

$verdict = ['posix' => \function_exists('posix_getuid')];

foreach (['poller' => rrdtool_function_create(...), 'boost' => boost_rrdtool_function_create(...)] as $name => $create) {
	$GLOBALS['probe']['path']  = CACTI_PATH_RRA . '/' . $name . '/ds_1.rrd';
	$GLOBALS['probe']['owner'] = [];

	$result         = $create(1, false, null);
	$verdict[$name] = ['result' => $result, 'file' => is_file($GLOBALS['probe']['path']), 'owner' => $GLOBALS['probe']['owner']];
}

finish($verdict);
