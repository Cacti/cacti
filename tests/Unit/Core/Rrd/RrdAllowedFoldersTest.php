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
require_once CACTI_PATH_LIBRARY . '/rrdcheck.php';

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

test('a refused update reports its samples as handled', function (): void {
	$updated = ['stale' => true];
	$files   = [];

	foreach ([1, 2] as $id) {
		$files[$this->root . "/disk2/device/$id.rrd"] = ['local_data_id' => $id, 'times' => [1700000000 => ['a' => '1']]];
	}

	expect(rrdtool_function_update($files, null, $updated))->toBe(0)
		->and($updated)->toBe(array_fill_keys(array_keys($files), [1700000000 => true]))
		->and(is_file($this->root . '/disk2/device/1.rrd'))->toBeFalse();
});

test('Boost skips a refused file without holding back the rest of its batch', function (): void {
	$values = '1700000000:1';

	expect(boost_rrdtool_function_update(1, $this->root . '/disk2/device/1.rrd', 'a', $values))->toBe('OK')
		->and(is_file($this->root . '/disk2/device/1.rrd'))->toBeFalse();
});

test('a stored path in a listed folder is used, also through a link in the RRA folder', function (): void {
	$options = &rrd_folder_test_options();
	$link    = CACTI_PATH_RRA . '/linked' . uniqid();
	$pipes   = [];

	symlink($this->root . '/disk2', $link);

	try {
		$paths = [$this->root . '/disk2/device/1.rrd', $this->root . '/disk2/new/1.rrd', $link . '/device/1.rrd'];

		foreach ($paths as $path) {
			expect(data_source_path_is_allowed($path))->toBeFalse()
				->and(rrdcheck_tune_rrdfile($path, 'DEL:in', 1, false, $pipes))->toContain('outside the RRA directory');
		}

		$options['rrd_additional_paths'] = $this->root . '/disk2';

		foreach ($paths as $path) {
			expect(data_source_path_is_allowed($path))->toBeTrue()
				->and(boost_expand_stream_rrd_path(1, $path))->toBe($path);
		}

		touch($paths[0]);

		$pipes = [fopen('php://temp', 'r+'), fopen('php://temp', 'r+')];
		fwrite($pipes[1], "OK\n");
		rewind($pipes[1]);

		expect(rrdcheck_tune_rrdfile($paths[0], 'DEL:in', 1, false, $pipes))->not->toContain('outside the RRA directory');
	} finally {
		unlink($link);
	}
});

test('a link without a target is not accepted in a listed folder', function (): void {
	$options                         = &rrd_folder_test_options();
	$options['rrd_additional_paths'] = $this->root . '/disk2';

	symlink($this->root . '/missing.rrd', $this->root . '/disk2/device/1.rrd');

	expect(data_source_path_is_allowed($this->root . '/disk2/device/1.rrd'))->toBeFalse()
		->and(data_source_path_is_allowed("/disk2/\0.rrd"))->toBeFalse();
});

test('an update of a realtime graph file passes the folder check', function (): void {
	$updated = [];
	$file    = $this->root . '/cache/user_1_2.rrd';

	touch($file);

	// the sample has an invalid name, so the update ends after the folder check without RRDtool
	rrdtool_function_update([$file => ['local_data_id' => 2, 'times' => [1700000000 => ['bad name' => '1']]]], null, $updated);

	expect($updated)->toBe([])
		->and((string) file_get_contents($this->root . '/cacti.log'))->toContain('Invalid Data Source name');
});

test('a process names a refused folder once and no more than five of them', function (): void {
	// the folders are remembered for the whole process, so this needs one of its own
	$code = 'function data_source_path_in_unavailable_folder($p) { return false; } define("CACTI_PATH_RRA", sys_get_temp_dir()); $GLOBALS["log"] = [];'
		. 'function cacti_log($m) { $GLOBALS["log"][] = $m; } function cacti_sizeof($a) { return count($a); }'
		. 'function rrd_check_path($p) { return false; } function data_source_path_in_additional_folder($p) { return false; }'
		. 'require $argv[1]; cacti_fixture_source_function($argv[2], "rrd_path_is_writable_location", "RefusedFolders");'
		. 'for ($i = 0; $i < 300; $i++) { \RefusedFolders\rrd_path_is_writable_location("/disk/$i/1.rrd"); \RefusedFolders\rrd_path_is_writable_location("/disk/$i/2.rrd"); } echo json_encode($GLOBALS["log"]);';

	exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' -- ' . escapeshellarg(dirname(__DIR__, 3) . '/Helpers/SourceSlice.php') . ' ' . escapeshellarg(CACTI_PATH_LIBRARY . '/rrd.php'), $output);

	$log = json_decode(implode('', $output), true);

	expect($log)->toHaveCount(5)
		->and($log[0])->not->toContain('any further folders')
		->and($log[4])->toContain('does not list any further folders');
});

test('a refused file without parsed values does not stop the update', function (): void {
	$updated = [];

	expect(rrdtool_function_update([$this->root . '/disk22/1.rrd' => ['local_data_id' => 1]], null, $updated))->toBe(0)
		->and($updated)->toBe([]);
});

test('samples and paths of a listed folder that cannot be reached are kept', function (): void {
	$options                         = &rrd_folder_test_options();
	$options['rrd_additional_paths'] = $this->root . '/unmounted';
	$link                            = CACTI_PATH_RRA . '/linked' . uniqid();

	symlink($this->root . '/unmounted', $link);

	try {
		foreach ([$this->root . '/unmounted/1.rrd', $link . '/7/1.rrd'] as $path) {
			$updated = [];
			$values  = '1700000000:1';

			rrdtool_function_update([$path => ['local_data_id' => 1, 'times' => [1700000000 => ['a' => '1']]]], null, $updated);

			expect(data_source_path_in_unavailable_folder($path))->toBeTrue()
				->and(data_source_path_is_allowed($path))->toBeFalse()
				->and($updated)->toBe([])
				->and(boost_rrdtool_function_update(1, $path, 'a', $values))->toStartWith('ERROR');
		}

		expect(data_source_path_in_unavailable_folder($this->root . '/disk2/1.rrd'))->toBeFalse()
			->and(data_source_path_in_unavailable_folder($this->root . '/unmounted/../disk2/1.rrd'))->toBeFalse()
			->and(data_source_path_in_unavailable_folder($this->root . '/unmounted2/1.rrd'))->toBeFalse();
	} finally {
		unlink($link);
	}
});

test('with an RRDtool proxy the listed folders are compared by name', function (): void {
	$options                         = &rrd_folder_test_options();
	$options['rrd_additional_paths'] = '/only/on/proxy/';
	$options['storage_location']     = 1;

	expect(data_source_path_is_allowed('/only/on/proxy/1.rrd'))->toBeTrue()
		->and(data_source_path_is_allowed('/only/on/proxy2/1.rrd'))->toBeFalse()
		->and(data_source_path_is_allowed('/only/on/proxy/../1.rrd'))->toBeFalse()
		->and(data_source_path_in_unavailable_folder('/only/on/proxy/1.rrd'))->toBeFalse();
});

test('a listed link to a folder that cannot be reached covers both of its names', function (): void {
	$options = &rrd_folder_test_options();
	$alias   = $this->root . '/cache/link.rrd';

	symlink($this->root . '/unmounted', $alias);

	foreach ([$alias, $alias . '/rra'] as $listed) {
		$options['rrd_additional_paths'] = $listed;
		$target                          = str_replace($alias, $this->root . '/unmounted', $listed);

		expect(data_source_path_in_unavailable_folder($listed . '/1.rrd'))->toBeTrue()
			->and(data_source_path_in_unavailable_folder($target . '/1.rrd'))->toBeTrue()
			->and(data_source_path_in_unavailable_folder($target . '2/1.rrd'))->toBeFalse()
			->and(data_source_path_in_unavailable_folder($this->root . '/disk2/1.rrd'))->toBeFalse();
	}
});

test('following links ends when they form a loop', function (): void {
	$loop = $this->root . '/cache/link.rrd';

	symlink($loop, $loop);

	expect(data_source_path_link_names($loop . '/1.rrd'))->toBe([$loop . '/1.rrd']);
});

test('a relative link is followed from the folder that holds it', function (): void {
	$options                         = &rrd_folder_test_options();
	$options['rrd_additional_paths'] = $this->root . '/unmounted';
	$link                            = $this->root . '/cache/link.rrd';

	symlink('../disk22/../unmounted', $link);

	expect(data_source_path_in_unavailable_folder($link . '/1.rrd'))->toBeTrue()
		->and(data_source_path_in_unavailable_folder($this->root . '/cache/1.rrd'))->toBeFalse();
});

test('an oddly written broken link neither hides its folder nor covers one that exists', function (): void {
	$options                         = &rrd_folder_test_options();
	$link                            = $this->root . '/cache/link.rrd';
	$options['rrd_additional_paths'] = $link;

	symlink('./.././unmounted', $link);

	expect(data_source_path_in_unavailable_folder($this->root . '/unmounted/1.rrd'))->toBeTrue();

	unlink($link);
	symlink($this->root . '/missing/../disk2', $link);

	expect(data_source_path_in_unavailable_folder($this->root . '/disk2/1.rrd'))->toBeFalse();
});
