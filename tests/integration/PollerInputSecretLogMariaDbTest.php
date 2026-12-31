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
 * cmd.php polls scripts and Script Server functions whose data input methods
 * take a password field. The log names each command with the password field
 * masked and the other arguments as they were run, and the scripts receive
 * the values as they were typed.
 */

/**
 * Runs the poller fixture once for all tests of this file.
 *
 * @return array The exit status of the fixture, its output, and the output decoded.
 */
function poller_input_secret_log() : array {
	static $result = null;

	if ($result === null) {
		$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', dirname(__DIR__) . '/fixtures/Core/Poller/PollerInputSecretLog.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
		$output  = (string) stream_get_contents($pipes[1]);
		$result  = [proc_close($process), $output, json_decode($output, true)];
	}

	return $result;
}

test('the PHP poller masks a password input field of a script in the log at every verbosity', function () : void {
	[$status, $output, $result] = poller_input_secret_log();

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

	expect($status)->toBe(0, $output);

	foreach (['low' => $failure, 'medium' => $medium, 'debug' => ["PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_input_secret.php' FUNC: 'ss_input_secret' PARMS: '127.0.0.1', '6379', '********', 'ok'", ...$medium]] as $verbosity => $lines) {
		expect($result[$verbosity]['status'])->toBe(0)
			->and($result[$verbosity]['secret'])->toBe(0)
			->and($result[$verbosity]['lines'])->toBe($lines);
	}
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');

test('the PHP poller keeps every form of a secret value out of the log and runs the scripts with the values as typed', function () : void {
	[$status, $output, $result] = poller_input_secret_log();

	// what each script and Script Server function received; a line feed is
	// not passed on, and a field without a value is left out
	$ran = [];

	foreach (['script', 'server'] as $kind) {
		foreach ([
			['absent', '127.0.0.1', 'Tok09Zq'],
			['backslash', '127.0.0.1', 'Tok05Zq\\back\\'],
			['blank', '127.0.0.1', '', 'Tok08Zq'],
			['dollar', '127.0.0.1', '$HOME$(id)Tok04Zq'],
			['dq', '127.0.0.1', 'eth0'],
			['dquote', '127.0.0.1', 'say "Tok02Zq" x'],
			['dropped', '127.0.0.1', 'Tok18Zq'],
			['echo', '127.0.0.1', 'Tok15Zq'],
			['empty', '127.0.0.1', '', '6379'],
			['first', 'Tok10Zq', '127.0.0.1', '6379'],
			['last', '127.0.0.1', '6379', 'Tok11Zq'],
			['moved', '127.0.0.1', 'Tok17Zq'],
			['newline', '127.0.0.1', 'Tok06ZqTok07Zq'],
			['pair', '127.0.0.1', 'Tok16Zq'],
			['prefix', '127.0.0.1', 'Tok19Zq'],
			['quote', '127.0.0.1', "it's 'Tok01Zq' x"],
			['short', '127.0.0.1', 'zq9'],
			['spaces', '127.0.0.1', 'two Tok03Zq words'],
			['stale', 'Tok14Zq', '127.0.0.1'],
			['two', 'Tok12Zq', '127.0.0.1', 'Tok13Zq'],
		] as $arguments) {
			$ran[] = [$kind, ...$arguments];
		}
	}

	expect($status)->toBe(0, $output);

	// neither in the lines of the poller nor in those of the Script Server itself
	foreach (['low', 'medium', 'debug'] as $verbosity) {
		expect($result[$verbosity]['logged'])->toBe([])
			->and($result[$verbosity]['server'])->toBe([])
			->and($result[$verbosity]['ran'])->toBe($ran);
	}
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');

test('the PHP poller masks a secret value that a script repeats and every quoted word of a command that its data input method no longer produces, and leaves the item of a Data Query as it is', function () : void {
	[$status, $output, $result] = poller_input_secret_log();

	$echo  = "PHP -q ROOT/scripts/secret_case.php echo '127.0.0.1' '********'";
	$short = "PHP -q ROOT/scripts/secret_case.php short '127.0.0.1' '********'";
	$low   = [
		"POLLER: Poller[1] PID[n] WARNING: Script:$echo, ErrorCode:3, Output:no login for ********",
		"POLLER: Poller[1] PID[n] WARNING: Script:$short, ErrorCode:3, Output:********",
	];
	$medium = [
		'POLLER: Poller[1] PID[n] Device[1] DS[28] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php stale ******** ********, output: 5',
		'POLLER: Poller[1] PID[n] Device[1] DS[29] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case stale ******** ********, output: 7',
		// a reply that repeats the value is masked before it is validated, which
		// would keep the digits of the value; the other replies are logged as validated
		'POLLER: Poller[1] PID[n] Device[1] DS[30] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php echo 127.0.0.1 ********, output: no login for ********',
		'POLLER: Poller[1] PID[n] Device[1] DS[31] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case echo 127.0.0.1 ********, output: no login for ********',
		'POLLER: Poller[1] PID[n] Device[1] DS[32] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php short 127.0.0.1 ********, output: ********',
		'POLLER: Poller[1] PID[n] Device[1] DS[33] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case short 127.0.0.1 ********, output: ********',
		'POLLER: Poller[1] PID[n] Device[1] DS[34] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php pair 127.0.0.1 ********, output: err:********',
		'POLLER: Poller[1] PID[n] Device[1] DS[35] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case pair 127.0.0.1 ********, output: err:********',
		// the script of the method was changed, its secret field was removed, and
		// the text before its script was changed, each after the poller cache was built
		'POLLER: Poller[1] PID[n] Device[1] DS[36] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php moved ******** ********, output: 5',
		'POLLER: Poller[1] PID[n] Device[1] DS[37] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case moved ******** ********, output: 7',
		'POLLER: Poller[1] PID[n] Device[1] DS[38] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php dropped ******** ********, output: 5',
		'POLLER: Poller[1] PID[n] Device[1] DS[39] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case dropped ******** ********, output: 7',
		'POLLER: Poller[1] PID[n] Device[1] DS[40] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php prefix ******** ********, output: 5',
		'POLLER: Poller[1] PID[n] Device[1] DS[41] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case prefix ******** ********, output: 7',
		// the item of a Data Query, whose command no method produces, is logged as it is
		'POLLER: Poller[1] PID[n] Device[1] DS[42] TT[n] SCRIPT: PHP -q ROOT/scripts/secret_case.php dq 127.0.0.1 eth0, output: 5',
		'POLLER: Poller[1] PID[n] Device[1] DS[43] TT[n] SERVER: ROOT/scripts/ss_secret_case.php ss_secret_case dq 127.0.0.1 eth0, output: 7',
		"POLLER: Poller[1] PID[n] WARNING: Command '$echo' exited with code 3, stderr: no login for ********",
		"POLLER: Poller[1] PID[n] WARNING: Command '$short' exited with code 3, stderr: ********",
		...$low,
	];
	// the Script Server has only its request line, which does not tell an
	// earlier command of a method from the command of a Data Query, so its own
	// debug lines mask the quoted words of both
	$debug = [
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'dq', '********', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'dropped', '********', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'echo', '127.0.0.1', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'moved', '********', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'pair', '127.0.0.1', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'prefix', '********', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'short', '127.0.0.1', '********'",
		"PHPSVR DEBUG: PID[n] CTR[n] INC: 'ss_secret_case.php' FUNC: 'ss_secret_case' PARMS: 'stale', '********', '********'",
		...$medium,
	];

	expect($status)->toBe(0, $output)
		->and($result['low']['cases'])->toBe($low)
		->and($result['medium']['cases'])->toBe($medium)
		->and($result['debug']['cases'])->toBe($debug);
})->skip(!getenv('CACTI_PROCESS_TEST_DSN'), 'Set CACTI_PROCESS_TEST_DSN to a disposable server');
