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
 * The "runs too often" gate of poller.php lets a run through once
 * (now - last run) * 1.3 reaches MAX_POLLER_RUNTIME, and --force skips it. A
 * previous run may still be polling at that point, since it may take up to
 * MAX_POLLER_RUNTIME. The run lock is taken once a start has passed the gate,
 * so only a start that will collect ends a previous run still going; one the
 * gate turns away leaves it alone. --force skips the gate but not the lock.
 * The lock itself is tested in PollerRunLockTest.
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

test('poller.php takes its run lock once a start has passed the gate, whether forced or not', function () {
	$source = file_get_contents(dirname(__DIR__, 4) . '/poller.php');
	$lock   = strpos($source, "\n\$poller_run_lock = poller_run_lock(");

	expect($lock)->toBeGreaterThan(strpos($source, "\nif ((isset(\$poller_lastrun)"))
		->and($lock)->toBeLessThan(strpos($source, "\nset_config_option('poller_lastrun_' . \$poller_id"))
		->and(substr($source, $lock - 120, 120))->not->toContain('$force');
});
