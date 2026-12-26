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

// Runs all of cli/splice_rrd.php outside of Cacti with the RRDtool binary and the files given as arguments.

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require_once dirname(__DIR__, 3) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

define('CACTI_SERVER_OS', 'unix');
define('CACTI_ESCAPE_CHARACTER', '"');

function read_config_option(string $name) : string {
	return $name === 'path_rrdtool' ? $GLOBALS['splice_binary'] : '';
}

foreach (['cacti_escapeshellcmd', 'cacti_escapeshellarg'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

// the script ends with exit() when it fails, so its mapped copy is removed here
register_shutdown_function(static function () : void {
	array_map(unlink(...), array_filter(array_keys($GLOBALS['cacti_fixture_source_map']), is_file(...)));
});

[, $GLOBALS['splice_binary'], $old, $new, $final] = $argv;

$_SERVER['argv'] = ['splice_rrd.php', '--oldrrd=' . $old, '--newrrd=' . $new, '--finrrd=' . $final];

cacti_fixture_map_require($root . '/cli/splice_rrd.php');
