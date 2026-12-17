<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* poller.php registers a run lock for its collector in the process registry before it does any
 * work, so a start that finds an earlier run of the same collector still going exits instead of
 * clearing poller_time and collecting alongside it. An earlier run is never taken over while it
 * is alive, however long it has run; its entry is stale only once its process is gone, or the pid
 * now names a process started after the entry was written. A pid registered on another host
 * cannot be tested here, so such an entry is left alone. The unchanged functions run in
 * tests/fixtures/Core/Poller/PollerRunLock.php against the real registry functions. */

namespace PollerRunLockTest;

const REGISTER = 'INSERT poller,master,2';

const REFUSAL = 'Poller[2] is still running from an earlier start, exiting without collecting';

function run(string $scenario, bool $force = false) : array {
	$argv  = array(PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 3) . '/fixtures/Core/Poller/PollerRunLock.php', $scenario);
	$pipes = array();

	if ($force) {
		$argv[] = 'force';
	}

	$process = proc_open($argv, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
	$stdout  = (string) stream_get_contents($pipes[1]);
	$stderr  = (string) stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status  = proc_close($process);
	$verdict = json_decode(trim((string) strrchr("\n" . trim($stdout), "\n")), true);

	expect($verdict)->toBeArray($stdout . $stderr);

	return $verdict + array('status' => $status, 'stderr' => $stderr);
}

function logged(array $out, string $text) : array {
	return array_values(array_filter($out['log'], fn ($line) => str_contains($line, $text)));
}

test('a free lock is taken', function () {
	$out = run('free');

	expect($out['result'])->toBeTrue()
		->and($out['writes'])->toBe(array(REGISTER));
});

test('an earlier run that is alive and within its timeout keeps the lock', function () {
	$out = run('alive');

	expect($out['result'])->toBeFalse()
		->and(logged($out, 'looks stuck'))->toBe(array())
		->and($out['writes'])->toBe(array(REGISTER));
});

test('an earlier run that is alive past its timeout keeps the lock and is reported as stuck', function () {
	$out = run('stuck');

	expect($out['result'])->toBeFalse()
		->and(logged($out, 'WARNING: Poller[2] earlier run'))->toHaveCount(1)
		->and(logged($out, 'looks stuck'))->toHaveCount(1)
		->and($out['writes'])->toBe(array(REGISTER));
});

test('the entry of an earlier run whose process is gone is retired and the lock taken', function ($scenario) {
	$out = run($scenario);

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'ended without releasing its run lock'))->toHaveCount(1)
		->and($out['writes'])->toBe(array(REGISTER, 'DELETE 7,poller,master', REGISTER));
})->with(array(
	'process gone'                     => 'dead',
	'pid reused by a younger process' => 'reused',
	'pid of this process'             => 'own',
));

test('a lock released between the registration and the read is taken', function () {
	$out = run('vanished');

	expect($out['result'])->toBeTrue()
		->and($out['writes'])->toBe(array(REGISTER, REGISTER));
});

test('an entry registered on another host whose heartbeat is older than its timeout is retired', function () {
	$out = run('expired');

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'WARNING: Poller[2] run lock of process'))->toHaveCount(1)
		->and(logged($out, 'other-host?.invalid'))->toHaveCount(1)
		->and($out['writes'])->toBe(array(REGISTER, 'DELETE 7,poller,master', REGISTER));
});

test('a registry without a processes table runs without the lock', function () {
	$out = run('missing');

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'WARNING: Poller[2] cannot take its run lock'))->toHaveCount(1)
		->and($out['writes'])->toBe(array());
});

test('an entry registered on another host with a fresh heartbeat is left alone and the lock refused', function () {
	$out = run('foreign');

	expect($out['result'])->toBeFalse()
		->and(logged($out, 'other-host.invalid'))->toHaveCount(1)
		->and($out['writes'])->toBe(array(REGISTER));
});

test('a lock that cannot be checked is not taken', function ($scenario) {
	expect(run($scenario)['result'])->toBeNull();
})->with(array(
	'registry unreadable' => 'unreadable',
));

test('a cron start refused by a live earlier run exits quietly, without output for cron to mail', function () {
	$out = run('block-alive');

	expect($out['status'])->toBe(0)
		->and($out['stderr'])->toBe('')
		->and(logged($out, '3 NOTE: ' . REFUSAL))->toHaveCount(1);
});

test('a forced start refused by a live earlier run fails', function () {
	$out = run('block-alive', true);

	expect($out['status'])->toBe(1)
		->and($out['stderr'])->toBe(REFUSAL . PHP_EOL)
		->and(logged($out, '2 NOTE: ' . REFUSAL))->toHaveCount(1);
});

test('a start whose lock cannot be checked collects nothing', function ($force) {
	$out = run('block-unreadable', $force);

	expect($out['status'])->toBe(1)
		->and(logged($out, 'ERROR: Poller[2] could not check its run lock, exiting without collecting'))->toHaveCount(1);
})->with(array('cron' => false, 'forced' => true));

test('a start that takes the lock releases it when it ends', function () {
	$out = run('block-free', true);

	expect($out['status'])->toBe(0)
		->and($out['result'])->toBe('continued')
		->and($out['writes'])->toBe(array(REGISTER, 'DELETE poller,master,2'));
});
