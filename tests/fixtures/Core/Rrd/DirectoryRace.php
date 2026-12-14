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

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

$GLOBALS['log'] = array();

// Another process creates the directory first, so this call reports a failure.
function mkdir($path, $mode) {
	if (basename($path) != 'missing') {
		\mkdir($path, $mode);
	}

	return false;
}

function cacti_log($message) {
	$GLOBALS['log'][] = preg_replace("/'.*'/", 'PATH', $message);
}

foreach (array('rrdtool_local_path_is_valid', 'rrdtool_create_structured_directory') as $function) {
	cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', $function, __NAMESPACE__);
}

$base = realpath(sys_get_temp_dir()) . '/cacti-rrd-race-' . getmypid();

\mkdir($base);

$verdict = array(
	'race'    => rrdtool_create_structured_directory($base, $base . '/12'),
	'log'     => $GLOBALS['log'],
	'missing' => rrdtool_create_structured_directory($base, $base . '/missing')
);

rmdir($base . '/12');
rmdir($base);

print json_encode($verdict) . "\n";
