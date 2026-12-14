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

/*
 * #8643: the Script Server marks the session as called by the poller on every
 * request, not only when the request loaded a script file, so a request for an
 * already-loaded function keeps the following quit silent. A request for a
 * script outside scripts/ and plugins/ is refused with U first.
 */

test('the Script Server request loop answers the poller and announces only a stand-alone shutdown', function ($mode, $output) {
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/ScriptServerRequestLoop.php', $mode],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->toBeResource();

	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	expect(proc_close($process))->toBe(0, (string) $stdout . $stderr)
		->and(json_decode(trim((string) $stdout), true))->toBe(['mode' => $mode, 'output' => $output]);
})->with([
	'request for a loaded function' => ['work', "U\nvalue:42\n"],
	'stand-alone quit'              => ['standalone', 'PHP Script Server Shutdown request received, exiting' . PHP_EOL],
]);
