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
 * Pins the current overlap behaviour of poller.php. It has no process lock:
 * the only guard against a second run is the "runs too often" gate, which lets
 * a run through once (now - last run) * 1.3 reaches MAX_POLLER_RUNTIME, and
 * --force skips it. A previous run may still be polling at that point, since
 * it may take up to MAX_POLLER_RUNTIME. Adding a lock is a design decision.
 */

namespace PollerOverlapGateFixture;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

defined('MAX_POLLER_RUNTIME') || define('MAX_POLLER_RUNTIME', 298);

function poller_overlap_gate(int $since_last, bool $force) : array {
	return \cacti_fixture_source_block(
		dirname(__DIR__, 4) . '/poller.php',
		__NAMESPACE__,
		'/\n(if \(\(isset\(\$poller_lastrun\) && isset\(\$poller_interval\) && \$poller_lastrun > 0\) && \(!\$force\)\) \{.*?\n\})\n/s',
		array('poller_start' => 100000 + $since_last, 'poller_lastrun' => 100000, 'poller_interval' => 300, 'force' => $force)
	);
}

test('a run that starts while the previous run may still be polling passes the gate', function ($since_last, $force) {
	/* reaching the end of the block means the gate did not exit */
	expect(poller_overlap_gate($since_last, $force)['poller_lastrun'])->toBe(100000);
	expect($since_last)->toBeLessThan(MAX_POLLER_RUNTIME);
})->with(array(
	'late in the previous run' => array((int) ceil(MAX_POLLER_RUNTIME / 1.3), false),
	'forced'                   => array(1, true),
));

test('poller.php takes no process lock before it clears poller_time', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/poller.php');

	expect($source)->not->toContain('register_process_start(')
		->and($source)->not->toContain('flock(');
});
