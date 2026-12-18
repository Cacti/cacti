<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Between SIGTERM and SIGKILL the poller waits for the processes it signalled. A pid whose start
 * time is no longer the one read before the signal names another process, as a reused pid does,
 * and is no longer waited for or killed. The unchanged functions run against this process. */

namespace PollerProcessesRunningTest;

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

function cacti_process_signalable($pid, $permission_denied_is_alive = true) {
	return posix_kill((int) $pid, 0);
}

function cacti_sizeof($value) {
	return is_countable($value) ? count($value) : 0;
}

if (!function_exists(__NAMESPACE__ . '\\poller_processes_running')) {
	foreach (array('poller_processes_running', 'poller_process_start', 'poller_process_stat') as $function) {
		\cacti_fixture_source_function(dirname(__DIR__, 4) . '/poller.php', $function, __NAMESPACE__);
	}
}

beforeEach(function () {
	if (!function_exists('posix_kill') || !is_readable('/proc/' . getmypid() . '/stat')) {
		$this->markTestSkipped('the start time of a process is read from /proc');
	}
});

test('a process whose start time is the one read before its signal is still running', function () {
	$pid = getmypid();

	expect(poller_processes_running(array($pid), array($pid => poller_process_start($pid))))->toBe(array($pid));
});

test('a pid whose start time has changed since its signal names another process and is not running', function () {
	$pid = getmypid();

	expect(poller_process_start($pid))->toBeString()
		->and(poller_processes_running(array($pid), array($pid => '1')))->toBe(array());
});

test('a pid without a recorded start time is judged by whether it runs', function () {
	expect(poller_processes_running(array(getmypid())))->toBe(array(getmypid()));
});
