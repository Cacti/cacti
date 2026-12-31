<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* A pid only names a process on the host that registered it, so the process registry records the
 * host of each registration and leaves another host's pids alone. Issues #9359 and #9360. The real
 * lib/poller.php functions run in tests/fixtures/Core/Poller/ProcessRegistryHosts.php against
 * scripted database answers. */

namespace ProcessRegistryHostsTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function probe(string $mode) : array {
	static $results = [];

	return $results[$mode] ??= \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Poller/ProcessRegistryHosts.php', [$mode]);
}

/** The statements a step ran, without their bound values. */
function statements(array $step) : array {
	return array_column($step['sql'], 0);
}

function host() : string {
	return substr((string) gethostname(), 0, 100);
}

/** The statements that replace a MEMORY registry, once no Boost run is registered in it. */
function swap_statements() : array {
	return [
		"SELECT GET_LOCK('cacti_process_registry_convert', 10)",
		"SELECT COUNT(*) FROM processes WHERE tasktype = 'boost' AND UNIX_TIMESTAMP(started) + IFNULL(timeout, 300) > UNIX_TIMESTAMP()",
		'DROP TABLE IF EXISTS processes_old',
		'DROP TABLE IF EXISTS processes_new',
		preg_replace('/\s+/', ' ', trim(probe('swap')['create'])),
		'RENAME TABLE processes TO processes_old, processes_new TO processes',
		'DROP TABLE IF EXISTS processes_old',
		"SELECT RELEASE_LOCK('cacti_process_registry_convert')",
	];
}

test('a MEMORY registry is replaced by an empty InnoDB table under a lock, once per process', function () {
	$first = probe('swap')['first'];

	expect($first['result'])->toBeTrue()
		->and(statements($first))->toBe(swap_statements())
		->and($first['log'])->toBe(['NOTE: Process registry table converted to InnoDB with a unique task key and host name'])
		->and(probe('swap')['create'])->toContain('CREATE TABLE IF NOT EXISTS `processes_new`')->toContain('`hostname` varchar(100)')->toContain('UNIQUE KEY `task`')
		->and(probe('swap')['again'])->toBe(['result' => true, 'sql' => [], 'log' => []]);
});

test('a MEMORY registry is left alone while a Boost run is registered in it, and replaced by a later call', function () {
	$deferred = probe('deferred');
	$waiting  = [
		"SELECT GET_LOCK('cacti_process_registry_convert', 10)",
		"SELECT COUNT(*) FROM processes WHERE tasktype = 'boost' AND UNIX_TIMESTAMP(started) + IFNULL(timeout, 300) > UNIX_TIMESTAMP()",
		"SELECT RELEASE_LOCK('cacti_process_registry_convert')",
	];

	expect($deferred['running']['result'])->toBeFalse()
		->and(statements($deferred['running']))->toBe($waiting)
		->and($deferred['running']['log'])->toBe(['NOTE: Boost is running, the process registry table is converted once its run has ended'])
		->and($deferred['unread']['result'])->toBeFalse()
		->and(statements($deferred['unread']))->toBe($waiting)
		->and($deferred['ended']['result'])->toBeTrue()
		->and(statements($deferred['ended']))->toBe(swap_statements())
		->and($deferred['ended']['log'])->toBe(['NOTE: Process registry table converted to InnoDB with a unique task key and host name']);
});

test('an InnoDB registry gains the task key and host name in place, keeping the newest row of a task', function () {
	$first = probe('alter')['first'];

	expect($first['result'])->toBeTrue()
		->and(statements($first)[1])->toStartWith('DELETE older FROM processes AS older INNER JOIN processes AS newer')
		->and(statements($first)[2])->toBe("ALTER TABLE processes ADD UNIQUE KEY `task` (`tasktype`, `taskname`, `taskid`), ADD COLUMN `hostname` varchar(100) NOT NULL DEFAULT '' AFTER `last_update`");

	$host = probe('alter_host')['first'];

	expect($host['result'])->toBeTrue()
		->and(statements($host)[1])->toBe("ALTER TABLE processes ADD COLUMN `hostname` varchar(100) NOT NULL DEFAULT '' AFTER `last_update`");
});

test('a registry another process converted while this one waited is left alone', function () {
	$first = probe('raced')['first'];

	expect($first['result'])->toBeTrue()
		->and(statements($first))->toBe([
			"SELECT GET_LOCK('cacti_process_registry_convert', 10)",
			"SELECT RELEASE_LOCK('cacti_process_registry_convert')",
		])
		->and($first['log'])->toBe([]);
});

test('a conversion that does not take is reported, and a lock that was not granted is not released', function () {
	$first = probe('failed')['first'];

	expect($first['result'])->toBeFalse()
		->and(statements($first))->not->toContain("SELECT RELEASE_LOCK('cacti_process_registry_convert')")
		->and($first['log'][0])->toStartWith('WARNING: Unable to convert the process registry table');
});

test('a registry whose shape cannot be read is read again on the next call', function () {
	expect(probe('unreadable')['first'])->toBe(['result' => false, 'sql' => [], 'log' => []])
		->and(probe('unreadable')['second']['result'])->toBeTrue();
});

test('without the host name column no row is judged, retired by host, or registered with a host', function () {
	$legacy = probe('legacy');

	expect($legacy['has_hostname'])->toBeFalse()
		->and($legacy['prune']['result'])->toBe(0)
		->and(statements($legacy['prune']))->not->toContain('SELECT * FROM processes WHERE hostname = ?')
		->and($legacy['retire'])->toBe(['result' => 0, 'sql' => [], 'log' => []])
		->and(statements($legacy['register']))->toBe([
			'INSERT IGNORE INTO processes (tasktype, taskname, taskid, pid, timeout, connection_id, started, last_update) VALUES (?, ?, ?, ?, ?, CONNECTION_ID(), NOW(), NOW())',
			'DELETE FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ?',
			'DELETE FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?',
		]);
});

test('a row is local when this host or no host registered it', function () {
	$registry = probe('registry');

	expect($registry['hostname'])->toBe([host(), true])
		->and($registry['is_local'])->toBe([true, true, true, false]);
});

test('a row is retired by its id and only a delete that removed it is counted', function () {
	$registry = probe('registry');

	expect($registry['retire']['result'])->toBeTrue()
		->and($registry['retire']['sql'][0])->toBe(['DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?', [2, 'test', 'child', 1, 999999999]])
		->and($registry['retire_missed'])->toBeFalse()
		->and($registry['retire_failed'])->toBeFalse();
});

test('a cleanup loop is given the rows it may signal, and another host\'s rows only expire', function () {
	$rows = probe('registry')['local_rows'];

	expect(array_column($rows['result'], 'hostname'))->toBe([host(), ''])
		->and($rows['sql'])->toBe([['DELETE FROM processes WHERE id = ? AND pid = ? AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()', [2, 999999999]]])
		->and(probe('registry')['local_none'])->toBe([]);
});

test('expired registrations this host did not make are retired for a task, including rows without a host', function () {
	$registry = probe('registry');

	expect($registry['retire_foreign']['result'])->toBe(3)
		->and($registry['retire_foreign']['sql'][0][0])->toContain('AND hostname != ?')
		->and($registry['retire_foreign']['sql'][0][1])->toBe(['test', 'child', host()])
		->and($registry['retire_foreign_failed'])->toBe(0)
		->and($registry['retire_foreign_none'])->toBe(0);
});

test('a row read earlier is held until it is released or expires', function () {
	$registry = probe('registry');

	expect($registry['held']['result'])->toBeTrue()
		->and(statements($registry['held'])[0])->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')
		->and($registry['released'])->toBeFalse();
});

test('prune retires expired rows without a host untested, and this host\'s rows whose process is gone', function () {
	$prune = probe('registry')['prune'];

	expect($prune['result'])->toBe(2)
		->and(statements($prune)[0])->toBe("DELETE FROM processes WHERE hostname = '' AND UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()")
		->and($prune['sql'][1])->toBe(['SELECT * FROM processes WHERE hostname = ?', [host()]])
		->and($prune['sql'][2][1][0])->toBe(1)
		->and($prune['sql'])->toHaveCount(3)
		->and(probe('registry')['prune_failed'])->toBe(0);
});

test('a task held by another host is taken over only once it has timed out, and never signalled', function () {
	$registry = probe('registry');

	expect($registry['start_foreign_expired']['result'])->toBeTrue()
		->and($registry['start_foreign_expired']['log'][0])->toStartWith('WARNING: Retiring timed-out process registered on another host without signalling it!')
		->and($registry['start_foreign_held']['result'])->toBeFalse()
		->and($registry['start_foreign_held']['log'][0])->toContain('Process is registered on another host and has not timed out')
		->and($registry['start_system_pid']['result'])->toBeTrue()
		->and($registry['start_system_pid']['log'][0])->toContain('reserved system PID')
		->and($registry['start_timed_out']['result'])->toBeTrue()
		->and($registry['start_running']['result'])->toBeFalse()
		->and($registry['start_exited']['result'])->toBeTrue()
		->and($registry['start_exited']['log'][0])->toContain('did not unregister first');
});

test('a registration names this host and reports a lost race', function () {
	$registry = probe('registry');
	$insert   = $registry['start_free']['sql'][1];

	expect($registry['start_free']['result'])->toBeTrue()
		->and($insert[0])->toContain('(tasktype, taskname, taskid, pid, timeout, hostname, connection_id, started, last_update)')
		->and(end($insert[1]))->toBe(host())
		->and($registry['start_lost']['result'])->toBeFalse()
		->and(end($registry['start_lost']['log']))->toContain('Another process registered first')
		->and($registry['register_failed'])->toBeFalse();
});

test('this host releases only its own registrations and those without a host', function () {
	$unregister = probe('registry')['unregister']['sql'];

	expect($unregister[0])->toBe(["DELETE FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ? AND hostname IN ('', ?)", ['test', 'child', 1, host()]])
		->and($unregister[1])->toBe(["DELETE FROM processes WHERE tasktype = ? AND taskname = ? AND taskid = ? AND pid = ? AND hostname IN ('', ?)", ['test', 'child', 1, 4242, host()]]);
});

test('the timeout sweep retires another host\'s timed-out row without signalling it', function () {
	$sweep = probe('registry')['sweep_foreign'];

	expect($sweep['log'][0])->toStartWith('ERROR: Process registered on another host timed out and was not signalled!')
		->and(end($sweep['sql'])[0])->toStartWith('DELETE FROM processes WHERE id = ?');
});

test('this host\'s timed-out task whose process still runs is signalled, retired and registered again', function () {
	$running = probe('running');
	$sql     = statements($running['start']);

	expect($running['start']['result'])->toBeTrue()
		->and($running['start']['log'][0])->toStartWith('ERROR: Process being killed due to timeout! (test, child, 1, Process ')
		->and($running['signalled'])->toBeTrue()
		->and($sql)->toContain('DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?')
		->and(end($sql))->toStartWith('INSERT IGNORE INTO processes (tasktype, taskname, taskid, pid, timeout, hostname');
});

test('a stale registration under a previous host name holds the task until it is cleared by hand', function () {
	$force = probe('force');

	expect($force['refused']['result'])->toBeFalse()
		->and(statements($force['refused']))->not->toContain('DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?')
		->and($force['cleared']['result'])->toBeTrue()
		->and(end($force['cleared']['sql']))->toBe(['DELETE FROM processes WHERE id = ? AND tasktype = ? AND taskname = ? AND taskid = ? AND pid = ?', [2, 'install', 'master', 0, 999999999]])
		->and($force['cleared']['log'])->toBe(['WARNING: Clearing a stale process registration by request! (install, master, 0, Host previous-name.invalid, Process 999999999, Started 2026-12-17 10:00:00)']);
});

test('clearing by hand removes this host\'s row whose process is gone, and reports a row it did not remove', function () {
	$force = probe('force');

	expect($force['local_dead']['result'])->toBeTrue()
		->and($force['local_dead']['log'][0])->toContain('Host ' . host() . ', Process 999999999')
		->and($force['own_pid']['result'])->toBeTrue()
		->and($force['none'])->toBe(['result' => false, 'sql' => [$force['none']['sql'][0]], 'log' => []])
		->and($force['raced']['result'])->toBeFalse()
		->and($force['raced']['log'])->toBe([])
		->and($force['pid_zero']['result'])->toBeTrue()
		->and($force['pid_wide']['result'])->toBeTrue()
		->and($force['no_table'])->toBe(['result' => false, 'sql' => [], 'log' => []]);
});

test('clearing by hand never removes the row of a process that still runs on this host', function ($case) {
	$live = probe('force')[$case];

	expect($live['result'])->toBeFalse()
		->and(statements($live))->each->not->toStartWith('DELETE')
		->and($live['log'][0])->toStartWith('NOTE: Not clearing the process registration, its process is still running on this host!');
})->with(['live', 'live_legacy', 'pid_one']);
