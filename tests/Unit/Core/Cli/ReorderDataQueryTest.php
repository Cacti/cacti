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

declare(strict_types = 1);

test('each data source gets its own index, and none is written for ID 0', function (string $dsn) : void {
	if ($dsn === '') {
		$this->markTestSkipped('Set CACTI_PROCESS_TEST_DSN to a disposable server');
	}

	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/ReorderDataQuery.php';
	$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $fixture, '--qid=all'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['CACTI_PROCESS_TEST_DSN' => $dsn] + getenv());
	$output  = explode(PHP_EOL, trim((string) stream_get_contents($pipes[1])));
	$error   = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $error)
		->and($error)->toBe('')
		->and(json_decode((string) end($output), true))->toBe([
			'0 11 kept 0 0 0',
			'101 11 ifName 5 1 7',
			'101 12 eth1 5 1 7',
			'101 13 9 5 1 7',
			'102 11 ifName 5 2 7',
			'102 12 eth2 5 2 7',
			'103 11 ifName 5 3 7',
			'103 12 eth3 5 3 7',
			'104 11 ifDescr 5 4 7',
			'104 12 gone 5 4 7',
		]);
})->with([
	'SQLite'  => ['sqlite::memory:'],
	'MariaDB' => [(string) getenv('CACTI_PROCESS_TEST_DSN')],
]);
