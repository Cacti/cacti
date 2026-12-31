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

test('a selection that names no device changes no graph or data source', function () : void {
	$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/fixtures/Core/DeviceRemoveZeroSelection.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$kept    = ['hosts' => [5], 'graphs' => [20, 50], 'data sources' => [100, 101, 500], 'active' => [100, 101, 500]];

	$ignored = $kept + ['poller commands' => ['0:1'], 'device cache hashes' => []];

	expect(proc_close($process))->toBe(0, $output)
		->and(json_decode($output, true))->toBe([
			'zero'                       => $kept,
			'empty string'               => $kept,
			'zero, keeping data sources' => $kept,
			'single device, zero'        => $ignored,
			'single device, negative'    => $ignored,
			'single device, real'        => [
				'hosts'               => [],
				'graphs'              => [20],
				'data sources'        => [100, 101],
				'active'              => [100, 101],
				'poller commands'     => ['0:1'],
				'device cache hashes' => ['poller_replicate_device_cache_crc_1'],
			],
			'zero and a device'          => ['hosts' => [], 'graphs' => [20], 'data sources' => [100, 101], 'active' => [100, 101]],
		]);
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');
