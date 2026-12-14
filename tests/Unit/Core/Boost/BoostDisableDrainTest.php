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
 * Turning Boost off must not strand the samples it buffered: the poller keeps
 * buffering and launching poller_boost.php until the buffer is written, so no
 * RRDfile receives a newer sample first and drops the buffered ones.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('samples keep going to the Boost buffer until the buffer left by a disabled Boost is written', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostDisableDrainProbe.php');

	expect($verdict['buffered']['direct'])->toBeFalse()
		->and($verdict['buffered']['sql'])->toBe(array(
			"INSERT IGNORE INTO poller_output_boost (local_data_id, rrd_name, time, output) VALUES (1388, 'proc', '2026-12-13 23:25:00', '150'),(1394, '', '2026-12-13 23:25:00', 'in:1 out:2')",
		))
		->and($verdict['drained'])->toBe(array('direct' => true, 'sql' => array(), 'events' => array('lock:boost.disabled.drain', 'lock:boost.archive.lifecycle', 'rows', 'release:boost.archive.lifecycle', 'release:boost.disabled.drain')))
		->and($verdict['off'])->toBe(array('direct' => true, 'row_checks' => 0))
		->and($verdict['queued'])->toBe(array('direct' => false, 'staged' => 1));
});

test('a failed buffer write keeps the samples in poller_output instead of writing them directly', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostDisableDrainProbe.php');

	expect($verdict['stage_failed'])->toBe(array('direct' => false, 'acknowledged' => 0, 'logs' => 1));
});

test('the poller launches Boost while a disabled Boost still has buffered samples', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostDisableDrainProbe.php');

	expect($verdict['bottom'])->toBe(array('disabled_draining' => 1, 'disabled_idle' => 0));
});

test('the buffering decision and insert run under the drain lock Boost takes to clear its flag', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostDisableDrainProbe.php');

	expect($verdict['buffered']['events'])->toBe(array('lock:boost.disabled.drain', 'lock:boost.archive.lifecycle', 'rows', 'release:boost.archive.lifecycle', 'insert', 'release:boost.disabled.drain'))
		->and($verdict['lock_busy'])->toBe(array('direct' => false, 'acknowledged' => 0, 'events' => array('lock:boost.disabled.drain')));
});

test('a rotation in progress keeps the poller buffering even when the live table looks empty', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/BoostDisableDrainProbe.php');

	expect($verdict['rotating'])->toBe(array(
		'direct' => false,
		'events' => array('lock:boost.disabled.drain', 'lock:boost.archive.lifecycle', 'insert', 'release:boost.disabled.drain'),
	));
});