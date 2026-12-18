<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* poller.php registers a run lock for its collector in the process registry before it does any
 * work. A start that finds an earlier run of the same collector still going on this host ends it,
 * with its unfinished data collectors, and collects in the same cycle, so a late run costs at most
 * one cycle. The earlier run gets SIGTERM and about two seconds to end, then it and the data
 * collectors still alive get SIGKILL. A cron start is turned away by an earlier run that started
 * too recently to be overdue, as a second cron entry is; --force ends it. A run this account
 * cannot signal is treated as one on another host. An entry whose process is gone, or whose pid now names a
 * younger process, is stale and retired without a signal; one whose pid cannot be checked here
 * expires with its heartbeat. A pid registered on another host cannot be signalled, so such an
 * entry is only retired once its heartbeat is older than its timeout, and until then the start is
 * refused. The unchanged functions run in tests/fixtures/Core/Poller/PollerRunLock.php against
 * the real registry functions and live stand-in processes. */

namespace PollerRunLockTest;

const REGISTER = 'INSERT poller,master,2';

const REFUSAL = 'Poller[2] is still running from an earlier start, exiting without collecting';

const RETIRE = 'DELETE 7,poller,master';

/* the entry of the earlier run passes to this start, as the registry records it, before anything is signalled */
function transfer(array $out) : string {
	return 'UPDATE ' . $out['pids']['self'] . ',600,' . substr((string) gethostname(), 0, 100);
}

/* then only the collector rows read before the earlier run was ended are cleared */
function takeover(array $out) : array {
	return array(REGISTER, transfer($out), 'DELETE 2,' . $out['pids']['polite'] . ',' . $out['pids']['stubborn']);
}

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

test('an earlier run that is still alive is ended with its unfinished data collectors and the lock taken', function ($scenario) {
	$out = run($scenario, true);

	expect($out['result'])->toBeTrue()
		->and($out['alive'])->toBe(array())
		->and($out['elapsed'])->toBeLessThan(2.0)
		->and(logged($out, '2 WARNING: Poller[2] earlier run, process'))->toHaveCount(1)
		->and(logged($out, 'is still running and is ended so this start can collect'))->toHaveCount(1)
		->and(logged($out, "2 WARNING: Termination poller process with pid"))->toHaveCount(2)
		->and(logged($out, 'earlier run, process ' . $out['pids']['master'] . ', did not end and was killed'))->toBe(array())
		->and($out['mail'])->toBe(array(
			'poller_run_takeover:2 3600',
			'Cacti System Warning: The earlier run of poller id 2 was still running at the next start and was ended, please investigate.',
		))
		->and($out['writes'])->toBe(takeover($out));
})->with(array(
	'within its timeout' => 'alive',
	'past its timeout'   => 'stuck',
));

test('an earlier run that ignores SIGTERM is killed after about two seconds', function () {
	if (!function_exists('pcntl_signal')) {
		$this->markTestSkipped('the stand-in for a hung run ignores SIGTERM through pcntl');
	}

	$out = run('hung', true);

	expect($out['result'])->toBeTrue()
		->and($out['alive'])->toBe(array())
		->and($out['elapsed'])->toBeGreaterThan(1.8)
		->and($out['elapsed'])->toBeLessThan(3.0)
		->and(logged($out, '2 WARNING: Poller[2] earlier run, process ' . $out['pids']['master'] . ', did not end and was killed'))->toHaveCount(1)
		->and($out['writes'])->toBe(takeover($out));
});

test('an earlier run whose pid cannot be checked here is ended while its heartbeat is recent', function () {
	$out = run('unproven');

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'is still running and is ended so this start can collect'))->toHaveCount(1)
		->and($out['writes'])->toBe(takeover($out));
});

test('a cron start is turned away by an earlier run that is not yet overdue and leaves it running', function () {
	$out = run('alive');

	expect($out['result'])->toBeFalse()
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and(logged($out, 'started 0 seconds ago and is not overdue'))->toHaveCount(1)
		->and($out['mail'])->toBe(array())
		->and($out['writes'])->toBe(array(REGISTER));
});

test('an earlier run this account cannot signal keeps the lock while its heartbeat is recent', function () {
	$out = run('unsignalled', true);

	expect($out['result'])->toBeFalse()
		->and(logged($out, 'cannot be signalled from this start and keeps the run lock'))->toHaveCount(1)
		->and(logged($out, 'is ended so this start can collect'))->toBe(array())
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and($out['mail'])->toBe(array())
		->and($out['writes'])->toBe(array(REGISTER));
});

test('an earlier run this account cannot signal is retired once its heartbeat is older than its timeout', function () {
	$out = run('abandoned', true);

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'cannot be signalled from this start, has had no heartbeat for 700 seconds and is retired'))->toHaveCount(1)
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and($out['writes'])->toBe(array(REGISTER, RETIRE, REGISTER));
});

test('without posix an earlier run on this host keeps the lock while its heartbeat is recent', function () {
	$out = run('noposix', true);

	expect($out['result'])->toBeFalse()
		->and(logged($out, 'cannot be signalled from this start and keeps the run lock'))->toHaveCount(1)
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and($out['writes'])->toBe(array(REGISTER));
});

test('without posix an earlier run on this host is retired once its heartbeat is older than its timeout', function () {
	$out = run('noposix-old', true);

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'has had no heartbeat for 700 seconds and is retired'))->toHaveCount(1)
		->and($out['writes'])->toBe(array(REGISTER, RETIRE, REGISTER));
});

test('an earlier run that ends just before its signal still lets this start collect, and its collectors are ended', function ($scenario) {
	$out = run($scenario, true);

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'ended as this start took over its run lock'))->toHaveCount(1)
		->and(logged($out, 'cannot be signalled from this start'))->toBe(array())
		->and($out['alive'])->toBe(array('master'))
		->and($out['writes'])->toBe(takeover($out));
})->with(array(
	'before the signal'               => 'vanishing',
	'before the check of the account' => 'ending',
));

test('a start that loses the entry of the earlier run to another start signals nothing and does not collect', function () {
	$out = run('raced', true);

	expect($out['result'])->toBeFalse()
		->and(logged($out, 'is being ended by another start'))->toHaveCount(1)
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and($out['mail'])->toBe(array())
		->and($out['writes'])->toBe(array(REGISTER, transfer($out)));
});

test('a cron start ends an overdue earlier run that is still alive with its collectors', function () {
	$out = run('overdue');

	expect($out['result'])->toBeTrue()
		->and($out['alive'])->toBe(array())
		->and(logged($out, 'is still running and is ended so this start can collect'))->toHaveCount(1)
		->and($out['writes'])->toBe(takeover($out));
});

test('an entry whose pid cannot be checked here and whose heartbeat is older than its timeout expires without a signal', function () {
	$out = run('silent');

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'cannot be checked on this host and has had no heartbeat for 700 seconds'))->toHaveCount(1)
		->and(logged($out, 'is ended so this start can collect'))->toBe(array())
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and($out['mail'])->toBe(array())
		->and($out['writes'])->toBe(array(REGISTER, 'DELETE 7,poller,master', REGISTER));
});

test('the entry of an earlier run whose process is gone is retired and the lock taken', function ($scenario) {
	$out = run($scenario);

	expect($out['result'])->toBeTrue()
		->and(logged($out, 'ended without releasing its run lock'))->toHaveCount(1)
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and($out['mail'])->toBe(array())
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
		->and($out['alive'])->toBe(array('master', 'polite', 'stubborn'))
		->and(logged($out, 'other-host.invalid'))->toHaveCount(1)
		->and($out['writes'])->toBe(array(REGISTER));
});

test('a lock that cannot be checked is not taken', function ($scenario) {
	expect(run($scenario)['result'])->toBeNull();
})->with(array(
	'registry unreadable' => 'unreadable',
));

test('a forced start that finds a live earlier run on this host ends it and collects in the same cycle', function () {
	$out = run('block-alive', true);

	expect($out['status'])->toBe(0)
		->and($out['result'])->toBe('continued')
		->and($out['stderr'])->toBe('')
		->and($out['alive'])->toBe(array())
		->and($out['writes'])->toBe(array_merge(takeover($out), array('DELETE poller,master,2')));
});

test('a cron start that finds an overdue earlier run ends it and collects in the same cycle', function () {
	$out = run('block-unproven');

	expect($out['status'])->toBe(0)
		->and($out['result'])->toBe('continued')
		->and($out['stderr'])->toBe('')
		->and($out['writes'])->toBe(array_merge(takeover($out), array('DELETE poller,master,2')));
});

test('a cron start refused by an earlier run exits quietly, without output for cron to mail', function ($scenario) {
	$out = run($scenario);

	expect($out['status'])->toBe(0)
		->and($out['stderr'])->toBe('')
		->and(logged($out, '3 NOTE: ' . REFUSAL))->toHaveCount(1);
})->with(array(
	'run on another host'    => 'block-foreign',
	'run not yet overdue'    => 'block-alive',
));

test('a forced start refused by a live earlier run on another host fails', function () {
	$out = run('block-foreign', true);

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
