<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

test('adding a discovered device applies the automation rules to it', function (array $arguments, array $calls) {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/DiscoveredDeviceAddProbe.php', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);
	$errors  = (string) stream_get_contents($pipes[2]);

	expect(proc_close($process))->toBe(0, $output . $errors)
		->and(json_decode($output, true))->toBe($calls);
})->with([
	'an added device keeps its system details first' => [['42'], [['add', '192.0.2.7'], ['update', ['Fixture Switch', 'switch', 'Rack 1', 'ops', 12345, 42]], ['rules', 42]]],
	'a device that was not added'                    => [['0'], [['add', '192.0.2.7']]],
	'a discovered row that has already gone'         => [['42', 'gone'], []],
]);
