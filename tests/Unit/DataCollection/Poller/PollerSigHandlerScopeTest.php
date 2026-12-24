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
 * poller.php's SIGTERM/SIGINT handler ends the collector processes of the
 * interrupted poller. Online remote collectors write poller_time on the main
 * database, so the table holds rows of every collector. The handler must only
 * signal and clear the rows of its own poller id: the other PIDs belong to
 * processes of other collectors, mostly on other hosts, and their rows tell
 * those collectors when their own processes have finished.
 */

test('the poller signal handler only ends and clears its own collector processes', function ($poller_id, $killed, $remaining) {
	if (!function_exists('pcntl_signal')) {
		$this->markTestSkipped('the poller installs its signal handler through pcntl');
	}

	$fixture = dirname(__DIR__, 3) . '/fixtures/PollerSigHandlerScope.php';

	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture) . ' ' . (int) $poller_id . ' 2>&1', $output, $status);

	$result = json_decode((string) end($output), true, 512, JSON_THROW_ON_ERROR);

	expect($status)->toBe(0);
	expect($result['killed'])->toBe($killed);
	expect($result['remaining'])->toBe($remaining);
})->with(array(
	'main poller'   => array(1, array(1001), array('2:2001', '3:3001')),
	'remote poller' => array(2, array(2001), array('1:1001', '1:1002', '3:3001')),
));
