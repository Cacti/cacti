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
 * cmd.php polls a script, a Script Server function and a failing script whose
 * data input methods take a password field. The log names each command with
 * the password field masked and the other arguments as they were run.
 */
test('the PHP poller masks a password input field of a script in the log at every verbosity', function () : void {
	$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/fixtures/Core/Poller/PollerInputSecretLog.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = (string) stream_get_contents($pipes[1]);

	$script  = 'SCRIPT: PHP -q ROOT/scripts/input_secret.php 127.0.0.1 6379 ********';
	$quoted  = "PHP -q ROOT/scripts/input_secret.php '127.0.0.1' '6379' '********' fail";
	$failure = [
		"POLLER: Poller[1] PID[n] WARNING: Invalid Response, Device[1] DS[3] $script fail, output: U",
		"POLLER: Poller[1] PID[n] WARNING: Script:$quoted, ErrorCode:3, Output:",
	];
	$medium = [
		"POLLER: Poller[1] PID[n] Device[1] DS[1] TT[n] $script ok, output: 5",
		'POLLER: Poller[1] PID[n] Device[1] DS[2] TT[n] SERVER: ROOT/scripts/ss_input_secret.php ss_input_secret 127.0.0.1 6379 ******** ok, output: 7',
		"POLLER: Poller[1] PID[n] Device[1] DS[3] TT[n] $script fail, output: U",
		"POLLER: Poller[1] PID[n] WARNING: Command '$quoted' exited with code 3, stderr: refused",
		...$failure,
	];

	expect(proc_close($process))->toBe(0, $output)
		->and(json_decode($output, true))->toBe([
			'low'    => ['status' => 0, 'secret' => 0, 'lines' => $failure],
			'medium' => ['status' => 0, 'secret' => 0, 'lines' => $medium],
			'debug'  => ['status' => 0, 'secret' => 0, 'lines' => [
				"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_input_secret.php' FUNC: 'ss_input_secret' PARMS: '127.0.0.1', '6379', '********', 'ok'",
				...$medium,
			]],
		]);
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');
