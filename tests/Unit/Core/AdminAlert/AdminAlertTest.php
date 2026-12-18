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

test('admin_email dispatches hooks, falls back to mail, and enforces envelope limits', function () {
	$root    = dirname(__DIR__, 4);
	$command = [
		PHP_BINARY,
		'-d',
		'sendmail_path=tests/fixtures/Core/admin-alert-sendmail.sh',
		'tests/fixtures/Core/admin_alert_probe.php',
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

	expect($status)->toBe(0)
		->and($stderr)->toBe('')
		->and($stdout)->toContain('48 checks passed');
});
