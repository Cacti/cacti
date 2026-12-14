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

// A resize.rrd left by an earlier run must not replace the RRDfile, so it is removed
// before RRDtool runs. This runs the unchanged rrdtool_tune_execute() with an unlink()
// that fails, which a real file cannot do for a user who may delete anything.

// Started before the slices load, so the changed-line gate credits the lines this fixture runs to lib/rrd.php.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 4) . '/include/global_constants.php';

$unlinks = array();
$log     = array();

function unlink($file) {
	$GLOBALS['unlinks'][] = $file;

	return false;
}

function read_config_option($name) {
	return '';
}

function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = 0) {
	$GLOBALS['log'][] = $message;
}

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_sizeof', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/functions.php', 'cacti_has_control_chars', __NAMESPACE__);
cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/rrd.php', 'rrdtool_tune_execute', __NAMESPACE__);

$directory = sys_get_temp_dir() . '/cacti-rrd-stale-' . getmypid();
$file      = $directory . '/x.rrd';
$runs      = 0;

mkdir($directory, 0700, true);
file_put_contents($file, 'original');
file_put_contents($directory . '/resize.rrd', 'from an earlier run');
chdir($directory);

$cwd = getcwd();

rrdtool_tune_execute($file, array('resize' => array('x.rrd 0 GROW 10')), static function () use (&$runs) {
	$runs++;

	return '';
});

$verdict = array(
	'runs'    => $runs,
	'content' => file_get_contents($file),
	'stale'   => file_get_contents($directory . '/resize.rrd'),
	'unlinks' => $unlinks === array($cwd . '/resize.rrd'),
	'log'     => $log === array("ERROR: Unable to remove '" . $cwd . "/resize.rrd', so '" . $file . "' was not resized")
);

chdir(sys_get_temp_dir());
\unlink($file);
\unlink($directory . '/resize.rrd');
rmdir($directory);

print json_encode($verdict, JSON_THROW_ON_ERROR) . "\n";
