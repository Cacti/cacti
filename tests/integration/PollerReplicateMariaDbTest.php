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

test('a sync changes the columns of a collector only as far as it was done', function () : void {
	$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/fixtures/Core/Poller/PollerReplicate.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);

	expect(proc_close($process))->toBe(0, $output)
		->and(json_decode($output, true))->toBe([
			'busy collector' => [
				'status'   => 0,
				'columns'  => ['2 before go', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => [],
				'owners'   => ['POLLER:2'],
			],
			'busy all' => [
				'status'   => 0,
				'columns'  => ['2 before go', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => [],
				'owners'   => ['POLLER:0'],
			],
			'long local sync' => [
				'status'   => 0,
				'columns'  => ['2 before go', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => [],
				'owners'   => ['POLLER:2'],
			],
			'dead local sync' => [
				'status'   => 0,
				'columns'  => ['2 now ', '3 now '],
				'next run' => [],
				'log'      => ['STATS: Poller ID 2 fully Replicated', 'STATS: Poller ID 3 fully Replicated'],
				'owners'   => ['POLLER:2'],
			],
			'other collector' => [
				'status'   => 0,
				'columns'  => ['2 before go', '3 now '],
				'next run' => ['2'],
				'log'      => ['STATS: Poller ID 3 fully Replicated'],
				'owners'   => ['POLLER:2'],
			],
			'synced' => [
				'status'   => 0,
				'columns'  => ['2 now ', '3 now '],
				'next run' => [],
				'log'      => ['STATS: Poller ID 2 fully Replicated', 'STATS: Poller ID 3 fully Replicated'],
			],
			'not requested' => [
				'status'   => 0,
				'columns'  => ['2 now ', '3 before '],
				'next run' => [],
				'log'      => ['STATS: Poller ID 2 fully Replicated'],
			],
			'unreachable' => [
				'status'   => 1,
				'columns'  => ['2 before on', '3 now '],
				'next run' => ['2'],
				'log'      => ['ERROR: Unable to connect to Remote Data Collector collector 2', 'WARNING: Poller ID 2 was not Replicated', 'STATS: Poller ID 3 fully Replicated'],
			],
			'requested meantime' => [
				'status'   => 0,
				'columns'  => ['2 now on', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => ['STATS: Poller ID 2 fully Replicated'],
			],
			'killed' => [
				'status'   => SIGKILL,
				'columns'  => ['2 before go', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => [],
			],
			'after the kill' => [
				'status'   => 0,
				'columns'  => ['2 now ', '3 before on'],
				'next run' => ['3'],
				'log'      => ['STATS: Poller ID 2 fully Replicated'],
			],
			'failed batch' => [
				'status'   => 1,
				'columns'  => ['2 before on', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => ['write refused', 'WARNING: Poller ID 2 was not Replicated'],
				'items'    => ['old:1'],
			],
			'failed tail' => [
				'status'   => 1,
				'columns'  => ['2 before on', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => ['write refused', 'WARNING: Poller ID 2 was not Replicated'],
				'items'    => ['in:1001', 'old:1'],
			],
			'failed delete' => [
				'status'   => 1,
				'columns'  => ['2 before on', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => ['write refused', 'WARNING: Poller ID 2 was not Replicated'],
				'items'    => ['in:1002', 'old:1'],
			],
			'retry' => [
				'status'   => 0,
				'columns'  => ['2 now ', '3 before on'],
				'next run' => ['3'],
				'log'      => ['STATS: Poller ID 2 fully Replicated'],
				'items'    => ['in:1002'],
			],
			'class data' => [
				'status'   => 0,
				'columns'  => ['2 before on', '3 before on'],
				'next run' => ['2', '3'],
				'log'      => ['STATS: Poller ID 2 fully Replicated'],
			],
		]);
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');
