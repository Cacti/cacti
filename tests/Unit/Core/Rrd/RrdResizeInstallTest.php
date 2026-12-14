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
		rrdtool_tune_execute($file, array('resize' => array('x.rrd 0 GROW 10')), static function () {
			file_put_contents('resize.rrd', 'resized');

			return true;
		});

		return (string) file_get_contents($file);
	});

	expect($content)->toBe('resized');
});

test('a failed resize leaves the RRDfile alone', function ($result, $partial) {
	$content = rrd_resize_in_directory(static function ($file) use ($result, $partial) {
		file_put_contents('resize.rrd', 'from an earlier run');
		file_put_contents(dirname($file) . '/resize.rrd', 'from an earlier run');

		rrdtool_tune_execute($file, array('resize' => array('x.rrd 0 GROW 10')), static function () use ($result, $partial) {
			if ($partial) {
				file_put_contents('resize.rrd', 'partly written');
			}

			return $result;
		});

		return (string) file_get_contents($file);
	});

	expect($content)->toBe('original');
})->with(array(
	'RRDtool error'              => array(false, false),
	'RRDtool stopped part way'   => array(false, true),
	'missing RRDtool executable' => array(null, false),
	'no file written'            => array(true, false)
));

test('a command counts as done only when RRDtool acknowledges it', function ($reply, $done) {
	$directory = sys_get_temp_dir() . '/cacti-rrd-acknowledge-' . getmypid();
	$saved     = isset($GLOBALS['config']['config_options_array']) ? $GLOBALS['config']['config_options_array'] : null;

	if (!defined('CACTI_LOCALE')) {
		define('CACTI_LOCALE', 'en-US');
	}

	mkdir($directory, 0700);
	file_put_contents($directory . '/rrdtool', "#!/bin/sh\ncat > /dev/null\nprintf '" . $reply . "'\n");
	chmod($directory . '/rrdtool', 0700);

	$GLOBALS['config']['is_web']               = false;
	$GLOBALS['config']['config_options_array'] = array('path_rrdtool' => $directory . '/rrdtool', 'log_verbosity' => 1, 'storage_location' => 0) + (array) $saved;

	try {
		expect(__rrd_execute('resize x.rrd 0 GROW 10', false, RRDTOOL_OUTPUT_BOOLEAN))->toBe($done);
	} finally {
		$GLOBALS['config']['config_options_array'] = $saved;

		unlink($directory . '/rrdtool');
		rmdir($directory);
	}
})->with(array(
	'complete'          => array('OK u:0.00 s:0.00 r:0.00\\n', true),
	'stopped part way'  => array('', false),
	'error'             => array('ERROR: opening x.rrd\\n', false),
	'OK inside a word'  => array('ERROR: BOOK 1\\n', false)
))->skipOnWindows();
