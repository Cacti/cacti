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

test('cactid startup handles fork, reconnect, and admin_alert notification', function (string $mode, string $enabled, int $expectedStatus) {
	$root    = dirname(__DIR__, 4);
	$command = [
		PHP_BINARY,
		$root . '/tests/fixtures/Core/cactid_startup_probe.php',
		'--case',
		$mode,
		$enabled,
	];
	$descriptors = [
		0 => ['pipe', 'r'],
		1 => ['pipe', 'w'],
		2 => ['pipe', 'w'],
	];
	$process = proc_open($command, $descriptors, $pipes, $root);
	expect($process)->toBeResource();

	fclose($pipes[0]);
	$stdout = stream_get_contents($pipes[1]);
	$stderr = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	$status = proc_close($process);

	expect($status)->toBe($expectedStatus)
		->and($stderr)->toBe('')
		->and($stdout)->toContain('STARTUP CASE PASSED');
})->with([
	'child / on'              => ['child', 'on', 0],
	'child / off'             => ['child', '', 0],
	'parent / on'             => ['parent', 'on', 0],
	'parent / off'            => ['parent', '', 0],
	'fork_failure / on'       => ['fork_failure', 'on', 1],
	'fork_failure / off'      => ['fork_failure', '', 1],
	'foreground / on'         => ['foreground', 'on', 0],
	'foreground / off'        => ['foreground', '', 0],
	'no_fork / on'            => ['no_fork', 'on', 0],
	'no_fork / off'           => ['no_fork', '', 0],
	'reconnect_failure / on'  => ['reconnect_failure', 'on', 0],
	'reconnect_failure / off' => ['reconnect_failure', '', 0],
]);
