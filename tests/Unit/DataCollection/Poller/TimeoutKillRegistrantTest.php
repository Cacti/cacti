<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* timeout_kill_registered_processes() runs from a different script than the task it ends, so it
 * cannot ask whether the pid runs its own script. It asks whether the pid is still the process
 * that registered the row: one that started before the row was written and runs PHP. */

namespace TimeoutKillRegistrantTest;

/** Run the real lib/poller.php functions in their own process, with fake database rows. */
function results() {
	static $results = null;

	if ($results === null) {
		$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Poller/TimeoutKillRegistrant.php';
		$pipes   = array();
		$process = proc_open(array(PHP_BINARY, '-d', 'display_errors=stderr', $fixture), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);

		expect($process)->not->toBeFalse();

		$output = stream_get_contents($pipes[1]);
		$error  = stream_get_contents($pipes[2]);

		fclose($pipes[1]);
		fclose($pipes[2]);

		expect(proc_close($process))->toBe(0, $error);

		$results = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
	}

	return $results;
}

beforeEach(function () {
	if (!is_dir('/proc/self')) {
		$this->markTestSkipped('procfs is required');
	}
});

test('a PHP process that started before the row was written is the registrant', function () {
	expect(results()['older_php'])->toBeTrue()
		->and(results()['comm_paren'])->toBeTrue()
		->and(results()['exe_hidden'])->toBeTrue()
		->and(results()['within_slack'])->toBeTrue()
		->and(results()['exe_replaced'])->toBeTrue();
});

test('a process that started after the row was written is not the registrant', function () {
	expect(results()['younger_php'])->toBeFalse();
});

test('a process that does not run PHP is not the registrant', function () {
	expect(results()['older_native'])->toBeFalse();
});

test('an unreadable identity is left to the caller', function () {
	expect(results()['no_identity'])->toBeNull()
		->and(results()['start_after_uptime'])->toBeNull()
		->and(results()['no_stat'])->toBeNull()
		->and(results()['invalid_pid'])->toBeFalse();
});

test('the sweep ends a timed-out task that a different script registered', function () {
	expect(results()['cross_script']['signaled'])->toBeTrue()
		->and(results()['cross_script']['log'])->toContain('Process killed due to timeout')
		->and(results()['cross_script']['unregistered'])->toBeTrue();
});

test('the sweep does not signal a pid that a newer process now holds, and retires the row', function () {
	expect(results()['recycled_same_script']['signaled'])->toBeFalse()
		->and(results()['recycled_same_script']['log'])->not->toContain('Process killed due to timeout')
		->and(results()['recycled_same_script']['unregistered'])->toBeTrue();
});

test('the sweep does not signal a program that is not PHP', function () {
	expect(results()['native']['signaled'])->toBeFalse()
		->and(results()['native']['unregistered'])->toBeTrue();
});
