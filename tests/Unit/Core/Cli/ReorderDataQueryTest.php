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

test('each data source gets its own index, and none is written for ID 0', function ($dsn) {
	if ($dsn === '') {
		$this->markTestSkipped('Set CACTI_PROCESS_TEST_DSN to a disposable server');
	}

	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/ReorderDataQuery.php';
	$process = proc_open(array(PHP_BINARY, '-d', 'xdebug.mode=off', $fixture, '--qid=all'), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, array('CACTI_PROCESS_TEST_DSN' => $dsn) + getenv());
	$output  = explode(PHP_EOL, trim((string) stream_get_contents($pipes[1])));
	$error   = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $error)
		->and($error)->toBe('')
		->and(json_decode(end($output), true))->toBe(array(
			'0 11 kept',
			'101 11 ifName',
			'101 12 eth1',
			'101 13 9',
			'102 11 ifName',
			'102 12 eth2',
			'103 11 ifName',
			'103 12 eth3',
			'104 11 ifDescr',
			'104 12 gone',
		));
})->with(array(
	'SQLite'  => array('sqlite::memory:'),
	'MariaDB' => array((string) getenv('CACTI_PROCESS_TEST_DSN')),
));
