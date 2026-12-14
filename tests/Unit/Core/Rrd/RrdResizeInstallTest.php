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

require_once dirname(__DIR__, 4) . '/lib/rrd.php';

function rrd_resize_in_directory(callable $run) {
	$previous  = getcwd();
	$directory = sys_get_temp_dir() . '/cacti-rrd-resize-' . getmypid();

	mkdir($directory . '/rra', 0700, true);
	file_put_contents($directory . '/rra/x.rrd', 'original');
	chdir($directory);

	try {
		return $run($directory . '/rra/x.rrd');
	} finally {
		chdir($previous);

		foreach (array('/rra/x.rrd', '/rra/resize.rrd', '/resize.rrd') as $file) {
			if (is_file($directory . $file)) {
				unlink($directory . $file);
			}
		}

		rmdir($directory . '/rra');
		rmdir($directory);
	}
}

beforeEach(function () {
	$GLOBALS['config']['base_path']       = dirname(__DIR__, 4);
	$GLOBALS['config']['cacti_server_os'] = 'unix';
});

test('a resized RRDfile is installed from the working directory', function () {
	$content = rrd_resize_in_directory(static function ($file) {
		rrdtool_tune_execute($file, array('resize' => array('x.rrd 0 GROW 10')), static function ($command) {
			if (strpos($command, 'info ') === 0) {
				return "filename = \"resize.rrd\"\nrrd_version = \"0003\"\n";
			}

			file_put_contents('resize.rrd', 'resized');

			return '';
		});

		return (string) file_get_contents($file);
	});

	expect($content)->toBe('resized');
});

test('a failed resize leaves the RRDfile alone', function ($result, $partial) {
	$content = rrd_resize_in_directory(static function ($file) use ($result, $partial) {
		file_put_contents('resize.rrd', 'from an earlier run');
		file_put_contents(dirname($file) . '/resize.rrd', 'from an earlier run');

		rrdtool_tune_execute($file, array('resize' => array('x.rrd 0 GROW 10')), static function ($command) use ($result, $partial) {
			if (strpos($command, 'info ') === 0) {
				return "ERROR: 'resize.rrd' is too small";
			}

			if ($partial) {
				file_put_contents('resize.rrd', 'partly written');
			}

			return $result;
		});

		return (string) file_get_contents($file);
	});

	expect($content)->toBe('original');
})->with(array(
	'RRDtool error'              => array("ERROR: opening 'x.rrd': No such file or directory", false),
	'RRDtool error, file begun'  => array('ERROR: short write', true),
	'RRDtool stopped part way'   => array('', true),
	'missing RRDtool executable' => array(null, false),
	'failed pipe'                => array(false, false),
	'no file written'            => array('', false)
));
