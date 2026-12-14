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

require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';

function rrd_resize_in_directory(callable $run) : mixed {
	$previous  = getcwd();
	$directory = sys_get_temp_dir() . '/cacti-rrd-resize-' . getmypid();

	mkdir($directory . '/rra', 0700, true);
	file_put_contents($directory . '/rra/x.rrd', 'original');
	chdir($directory);

	try {
		return $run($directory . '/rra/x.rrd');
	} finally {
		chdir($previous);

		foreach (['/rra/x.rrd', '/rra/resize.rrd', '/resize.rrd'] as $file) {
			if (is_file($directory . $file)) {
				unlink($directory . $file);
			}
		}

		rmdir($directory . '/rra');
		rmdir($directory);
	}
}

test('a resized RRDfile is installed from the working directory', function (): void {
	$content = rrd_resize_in_directory(static function (string $file) : string {
		rrdtool_tune_execute($file, ['resize' => ['x.rrd 0 GROW 10']], static function () : string {
			file_put_contents('resize.rrd', 'resized');

			return '';
		});

		return (string) file_get_contents($file);
	});

	expect($content)->toBe('resized');
});

test('a failed resize leaves the RRDfile alone', function (): void {
	$content = rrd_resize_in_directory(static function (string $file) : string {
		file_put_contents('resize.rrd', 'from an earlier run');
		file_put_contents(dirname($file) . '/resize.rrd', 'from an earlier run');

		rrdtool_tune_execute($file, ['resize' => ['x.rrd 0 GROW 10']], static fn () : bool => false);

		return (string) file_get_contents($file);
	});

	expect($content)->toBe('original');
});
