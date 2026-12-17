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

test('a MEMORY registry is replaced by an empty InnoDB table under a lock, once per process', function () {
	$first = probe('swap')['first'];

	expect($first['result'])->toBeTrue()
		->and(statements($first))->toBe([
			"SELECT GET_LOCK('cacti_process_registry_convert', 10)",
			'DROP TABLE IF EXISTS processes_old',
			'DROP TABLE IF EXISTS processes_new',
			preg_replace('/\s+/', ' ', trim(probe('swap')['create'])),
			'RENAME TABLE processes TO processes_old, processes_new TO processes',
			'DROP TABLE IF EXISTS processes_old',
			"SELECT RELEASE_LOCK('cacti_process_registry_convert')",
		])
		->and($first['log'])->toBe(['NOTE: Process registry table converted to InnoDB with a unique task key and host name'])
		->and(probe('swap')['create'])->toContain('CREATE TABLE IF NOT EXISTS `processes_new`')->toContain('`hostname` varchar(100)')->toContain('UNIQUE KEY `task`')
		->and(probe('swap')['again'])->toBe(['result' => true, 'sql' => [], 'log' => []]);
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

test('the registry shape is read once per process when the table is current', function () {
	$reads = probe('reads');

	expect($reads['current'])->toBe([true, true, true])
		->and($reads['current_reads'])->toHaveCount(1);

	/* the subqueries name the table, as correlating them on the outer row scans every table */
	expect($reads['current_reads'][0])
		->toContain("t.TABLE_SCHEMA = SCHEMA() AND t.TABLE_NAME = 'processes'")
		->toContain("s.TABLE_SCHEMA = SCHEMA() AND s.TABLE_NAME = 'processes'")
		->toContain("c.TABLE_SCHEMA = SCHEMA() AND c.TABLE_NAME = 'processes'")
		->not->toContain('= t.TABLE_SCHEMA')
		->not->toContain('= t.TABLE_NAME');
});

test('a converted registry is not read again to learn it has the host name column', function () {
	/* before the lock, under it, and the judgement after; has_hostname() adds no fourth read */
	expect(probe('converted_reads'))->toBe(['converted' => [true, true], 'converted_reads' => 3]);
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
