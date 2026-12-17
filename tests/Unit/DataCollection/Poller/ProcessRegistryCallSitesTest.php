<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* The scripts that start children share the process registry with other hosts. Issue #9360. Their
 * cleanup loops may only test, signal and release rows this host registered, and their child
 * counters retire the expired registrations this host did not make first, so a child that died
 * on another host does not hold the count. The unchanged functions run in
 * tests/fixtures/Core/Poller/ProcessRegistryCallSites.php against recorded registry calls. */

namespace ProcessRegistryCallSitesTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function results() : array {
	static $results = null;

	return $results ??= \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Poller/ProcessRegistryCallSites.php');
}

/** What a cleanup loop does with a running local child, a gone local child and another host's child. */
const LOCAL_CLEANUP = [
	['local_rows', 3],
	['kill', 4243],
	['unregister', 'task', 'child', 4243],
	['unregister', 'task', 'child', 4244],
];

test('a child counter retires expired registrations made elsewhere before it counts', function ($script, $tasktype, $taskname) {
	$result = results()[$script];

	expect($result['count'])->toBe(['2', 0])
		->and($result['counting'])->toBe([
			['retire_expired_foreign', $tasktype, $taskname],
			['retire_expired_foreign', $tasktype, $taskname],
		]);
})->with([
	'float_rrdfiles'       => ['float', 'rfloat', 'child'],
	'rebuild_poller_cache' => ['pushout', 'pushout', 'child'],
	'dsstats'              => ['dsstats', 'dsstats', 'dchild'],
	'rrdcheck'             => ['rrdcheck', 'rrdcheck', 'bchild'],
	'poller_commands'      => ['commands', 'commands', 'child'],
]);

test('a cleanup loop leaves the child another host registered alone', function ($script) {
	expect(results()[$script]['cleanup'])->toBe(LOCAL_CLEANUP);
})->with(['float', 'pushout', 'dsstats', 'rrdcheck', 'commands', 'batchgapfix']);

test('batchgapfix --force reports every registered process it found but signals only its own', function () {
	expect(results()['batchgapfix']['output'])->toBe(implode(PHP_EOL, [
		'NOTE: Looking for and killing running processes.',
		'NOTE: Found 3 running processes.',
		'NOTE: Process with PID: 4243 being killed.',
		'NOTE: Process with PID: 4244 is no longer running or does not match the registered command.',
	]) . PHP_EOL);
});
