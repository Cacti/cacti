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

/*
 * The Audit Log behaviour suite (tests/fixtures/Audit) runs lib/audit.php
 * against stand-ins for the Cacti db_*, settings and request functions.  The
 * stand-ins replace core functions, so the suite runs in its own process with
 * tests/phpunit-audit-log.xml and never shares one with the Unit suite.
 */

test('the Audit Log behaviour suite passes', function () {
	$root    = dirname(__DIR__, 3);
	$command = [PHP_BINARY, '-d', 'display_errors=stderr', $root . '/include/vendor/bin/pest', '--configuration=' . $root . '/tests/phpunit-audit-log.xml', '--colors=never'];
	$pipes   = [];
	$process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);

	expect($process)->toBeResource();

	$output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	expect($status)->toBe(0, $output)
		->and($output)->toMatch('/Tests:\s+\d+ passed/');
});
