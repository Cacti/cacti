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

// Started first, so the changed-line gates credit the lines these tests run to the real files.
require_once dirname(__DIR__, 3) . '/Helpers/RequestCoverage.php';
require_once dirname(__DIR__, 3) . '/Helpers/UnitStubs.php';
require_once CACTI_PATH_LIBRARY . '/rrd.php';
require_once CACTI_PATH_LIBRARY . '/boost.php';

/**
 * Where the options are cached for this process, so a test can set one without a database.
 */
function &rrd_folder_test_options(): array {
	if (CACTI_WEB) {
		$_SESSION[OPTIONS_WEB] ??= [];

		return $_SESSION[OPTIONS_WEB];
	}

	$GLOBALS['config'][OPTIONS_CLI] ??= [];

	return $GLOBALS['config'][OPTIONS_CLI];
}

beforeEach(function (): void {
	$options     = &rrd_folder_test_options();
	$this->saved = $options;
	$this->root  = realpath(sys_get_temp_dir()) . '/rrdfolders' . uniqid();

	mkdir($this->root . '/disk2/device', 0700, true);
	mkdir($this->root . '/disk22', 0700);
	mkdir($this->root . '/cache', 0700);

	$options['rrd_additional_paths'] = '';
	$options['realtime_cache_path']  = $this->root . '/cache/';
	$options['storage_location']     = 0;
	$options['log_destination']      = 1;
	$options['path_cactilog']        = $this->root . '/cacti.log';
	$options['log_verbosity']        = 2;
});

afterEach(function (): void {
	$options = &rrd_folder_test_options();
	$options = $this->saved;

	foreach (['/cacti.log', '/disk2/device/1.rrd', '/cache/link.rrd', '/cache/user_1_3.rrd', '/cache/user_1_2.rrd'] as $file) {
		if (is_link($this->root . $file) || is_file($this->root . $file)) {
			unlink($this->root . $file);
		}
	}

	foreach (['/disk2/device', '/disk2', '/disk22', '/cache', ''] as $folder) {
		rmdir($this->root . $folder);
	}
});

test('an RRDfile in the RRA folder may be written', function (): void {
	expect(rrd_path_is_writable_location(CACTI_PATH_RRA . '/1/1.rrd'))->toBeTrue()
		->and(rrd_path_is_writable_location(CACTI_PATH_RRA . '/../1.rrd'))->toBeFalse();
});

test('an RRDfile elsewhere may be written only when its folder is listed', function (): void {
	$options = &rrd_folder_test_options();
	$inside  = $this->root . '/disk2/device/1.rrd';

	expect(rrd_path_is_writable_location($inside))->toBeFalse();

	$options['rrd_additional_paths'] = "relative\n  " . $this->root . "/disk2/ \r\n" . $this->root . '/missing';

	expect(rrd_path_is_writable_location($inside))->toBeTrue()
		->and(rrd_path_is_writable_location($this->root . '/disk22/1.rrd'))->toBeFalse()
		->and(rrd_path_is_writable_location($this->root . '/disk2/../disk22/1.rrd'))->toBeFalse()
		->and(rrd_path_is_writable_location($this->root . '/missing/1.rrd'))->toBeFalse();
});

test('a folder that is missing, relative or the root of the file system is not used', function (): void {
	expect(rrd_additional_folders("/\n\nrra\n" . $this->root . "/missing\n" . $this->root . '/disk2'))->toBe([$this->root . '/disk2'])
		->and(rrd_additional_folders(''))->toBe([]);
});

test('only the files of realtime graphs are accepted in the cache directory', function (): void {
	symlink($this->root . '/disk2/device/1.rrd', $this->root . '/cache/user_1_3.rrd');

	expect(rrd_is_realtime_cache_file($this->root . '/cache/user_1_2.rrd'))->toBeTrue()
		->and(rrd_is_realtime_cache_file($this->root . '/cache/user_' . str_repeat('a', 64) . '_2.rrd'))->toBeTrue()
		->and(rrd_is_realtime_cache_file($this->root . '/cache/other.rrd'))->toBeFalse()
		->and(rrd_is_realtime_cache_file($this->root . '/cache/user_1_3.rrd'))->toBeFalse()
		->and(rrd_is_realtime_cache_file($this->root . '/disk2/user_1_2.rrd'))->toBeFalse()
		->and(rrd_is_realtime_cache_file($this->root . '/cache/user_1_2.rrd', ''))->toBeFalse();
});

test('a refused update is not reported as done and is logged once for its folder', function (): void {
	$updated = ['stale' => true];
	$files   = [];

	foreach ([1, 2] as $id) {
		$files[$this->root . "/disk2/device/$id.rrd"] = ['local_data_id' => $id, 'times' => [1700000000 => ['a' => '1']]];
	}

	expect(rrdtool_function_update($files, null, $updated))->toBe(0)
		->and($updated)->toBe([])
		->and(is_file($this->root . '/disk2/device/1.rrd'))->toBeFalse()
		->and(substr_count((string) file_get_contents($this->root . '/cacti.log'), 'Refusing to write RRDfiles'))->toBe(1);
});

test('Boost refuses the same file and keeps its samples', function (): void {
	$values = '1700000000:1';

	expect(boost_rrdtool_function_update(1, $this->root . '/disk2/device/1.rrd', 'a', $values))->toStartWith('ERROR')
		->and(is_file($this->root . '/disk2/device/1.rrd'))->toBeFalse();
});
