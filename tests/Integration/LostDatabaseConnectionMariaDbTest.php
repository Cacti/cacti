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

test('a lost connection is replaced, and no other one', function () : void {
	$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/Fixtures/Core/LostDatabaseConnection.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$ended   = static fn (mixed $end) : array => [true, true, false, false, $end, false, true, true, true];
	$back    = [[false, false, false], true, 'default ', 'default ', 2];

	expect(proc_close($process))->toBe(0, $output)
		->and(json_decode($output, true))->toBe([
			'second' => [
				'written'         => [true, [1, 1], [], ['second']],
				'replaced'        => [true, 'second ', true],
				'default is open' => [true, 'default ', true],
				'waited once'     => true,
			],
			'default' => [
				'written'        => [true, ['default'], ['second']],
				'replaced'       => [true, 'default '],
				'second is open' => [true, 'second '],
			],
			'checked'     => [[[true, false, true, false, 'default ', 'second ', 'second ']], 2, []],
			'transaction' => [
				// an error, as not every caller checks the result of a commit
				'commit'   => $ended(2006),
				'rollback' => $ended(false),
				'begin'    => [true, true, true],
				'notes'    => ['second', 'commit', 'rollback', 'begin'],
			],
			'no server' => [
				'failed'          => [false],
				'waited once'     => true,
				'default is open' => ['default ', ['default']],
				'messages'        => ['ERROR: The database connection was lost and could not be replaced, server SERVER'],
			],
			'server is back'            => [true, 'second ', 'second '],
			'default is back'           => ['db_check_reconnect' => $back, 'db_connect_real' => $back],
			'batch insert'              => [true, 2, true, true],
			'lost again'                => [false, true, 'second '],
			'switched'                  => ['default ', 'second ', true, 'second '],
			'switched to nothing'       => false,
			'switched back'             => ['default ', 'second ', 2],
			'forgotten'                 => 2,
			'closed by the lost handle' => [null, 2],
			'batch'                     => [false, false, false],
			'foreign'                   => [false, false, 1],
			'config.php changed'        => [true, 'default ', true, 'default ', true, 'second '],
			'closed'                    => [true, 'second '],
		]);
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');
