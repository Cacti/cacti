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

$GLOBALS['mkdir_race'] = false;

// Another process creates the directory first, so this call reports a failure.
function mkdir(string $path, int $mode, bool $recursive) : bool {
	\mkdir($path, $mode, $recursive);

	if ($GLOBALS['mkdir_race']) {
		return false;
	}

	return true;
}

load_rrd_functions('rrd_check_path', 'rrd_additional_folders', 'rrd_is_realtime_cache_file', 'rrd_path_is_writable_location', 'rrdtool_file_exists', 'rrdtool_valid_ds_name', 'rrdtool_function_create');

$run = static function (string $name, callable $create) : array {
	$GLOBALS['probe']['path']    = CACTI_PATH_RRA . '/' . $name . '/ds_1.rrd';
	$GLOBALS['probe']['execute'] = static function () use ($create) : string {
		$create($GLOBALS['probe']['path']);

		return '';
	};
	$GLOBALS['probe']['owner'] = [];
	$GLOBALS['probe']['log']   = [];

	rrdtool_function_create(1, false);

	return ['owner' => $GLOBALS['probe']['owner'], 'log' => preg_replace("/'.*'/", 'PATH', $GLOBALS['probe']['log'])];
};

$GLOBALS['probe']['options']['extended_paths'] = 'on';
touch(CACTI_PATH_RRA . '/target');

$verdict = [
	'regular' => $run('regular', static fn (string $path) : bool => touch($path)),
	'symlink' => $run('symlink', static fn (string $path) : bool => symlink(CACTI_PATH_RRA . '/target', $path)),
	'shared'  => $run('shared', static fn (string $path) : bool => link(CACTI_PATH_RRA . '/target', $path))
];

$GLOBALS['mkdir_race'] = true;
$verdict['race']       = $run('race', static fn (string $path) : bool => touch($path));

finish($verdict);
