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

$root = dirname(__DIR__, 4);

foreach (['rrd_listed_folders', 'rrd_additional_folders', 'data_source_path_is_plain', 'data_source_path_in_additional_folder', 'data_source_path_link_names', 'data_source_path_in_unavailable_folder'] as $function) {
	\cacti_fixture_source_function($root . '/lib/functions.php', $function, __NAMESPACE__);
}

load_rrd_functions('rrd_check_path', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_valid_ds_name', 'rrdtool_create_file');
\cacti_fixture_source_function($root . '/lib/boost.php', 'boost_rrdtool_function_create', __NAMESPACE__);

$run = static function (string $path) : array {
	$GLOBALS['probe']['path']     = $path;
	$GLOBALS['probe']['commands'] = [];
	$GLOBALS['probe']['log']      = [];

	return [
		'result'   => boost_rrdtool_function_create(1, true, null),
		'commands' => $GLOBALS['probe']['commands'],
		'log'      => $GLOBALS['probe']['log']
	];
};

$verdict            = ['refused' => $run('/elsewhere/ds_1.rrd'), 'allowed' => $run(CACTI_PATH_RRA . '/ds_1.rrd')];
$verdict['created'] = file_exists(CACTI_PATH_RRA . '/ds_1.rrd');

finish($verdict);
