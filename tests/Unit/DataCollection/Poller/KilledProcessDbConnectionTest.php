<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* A signal ends a Cacti process but not the statement it was running: the server keeps running it,
 * holding its locks, until it finishes. Issue #3698. A process records its connection when it
 * registers, and whoever retires its row for a timeout or an exit ends that connection. */

namespace KilledProcessDbConnectionTest;

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/** Run the real lib/poller.php functions in their own process, with fake database rows. */
function results() {
	static $results = null;

	return $results ??= \cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/Poller/KilledProcessDbConnection.php');
}

test('a process records its database connection when it registers', function () {
	expect(results()['register'][0])->toContain('connection_id')->toContain('CONNECTION_ID()')
		->and(results()['register'][1])->toBe(['boost', 'master', 1, 4242, 300, substr((string) gethostname(), 0, 100)]);
});

test('registering still works before the upgrade adds the column', function () {
	expect(results()['register_old'][0])->not->toContain('connection_id');
});

test('a process sees the host name column that another process added after it first looked', function () {
	[$insert, $delete] = results()['before_conversion'];

	expect($insert[0])->not->toContain('hostname')
		->and($delete[0])->not->toContain('hostname');

	[$insert, $delete] = results()['after_conversion'];

	expect($insert[0])->toContain('hostname')
		->and(end($insert[1]))->toBe(substr((string) gethostname(), 0, 100))
		->and($delete[0])->toContain("hostname IN ('', ?)");
});

test('expired rows this host did not make, including rows without a host name, are retired unsignalled', function () {
	[$retired, $sql] = results()['retire_foreign'];

	expect($retired)->toBe(1)
		->and($sql)->toHaveCount(1)
		->and($sql[0][0])->toContain('hostname != ?')->toContain('UNIX_TIMESTAMP(started) + timeout < UNIX_TIMESTAMP()')
		->and($sql[0][1])->toBe(['boost', 'child', substr((string) gethostname(), 0, 100)]);
});

test('a row read earlier is held until it is released, and is treated as held when it cannot be read', function () {
	[$held, $sql] = results()['held'];

	expect($held)->toBeTrue()
		->and($sql[0][0])->toStartWith('DELETE FROM processes WHERE id = ? AND pid = ?')->toContain('timeout < UNIX_TIMESTAMP()')
		->and($sql[1][1])->toBe([9, 4242])
		->and(results()['released'])->toBeFalse()
		->and(results()['unreadable'])->toBeTrue();
});

test('only a live connection of this user other than our own is ended', function () {
	expect(results()['kill_none'])->toBe([false, []])
		->and(results()['kill_gone'][0])->toBeFalse()
		->and(results()['kill_gone'][1])->toBe([])
		->and(results()['kill_gone'][2])->toContain('ID != CONNECTION_ID()')->toContain('CURRENT_USER()')
		->and(results()['kill_live'][0])->toBeTrue()
		->and(results()['kill_live'][1])->toBe(['KILL QUERY ID 5001', 'KILL CONNECTION 77'])
		->and(results()['kill_live'][2][0])->toContain('connection 77');
});

test('the running statement is ended before the connection, by query id on MariaDB', function () {
	expect(results()['kill_mysql'])->toBe([true, ['KILL QUERY 77', 'KILL CONNECTION 77']])
		->and(results()['kill_idle'])->toBe([true, ['KILL CONNECTION 77']])
		->and(results()['kill_closed'])->toBeTrue()
		->and(results()['kill_both_failed'])->toBeFalse();
});

test('a recorded connection is left alone once the server has restarted since the process registered', function () {
	expect(results()['kill_restarted'])->toBe([false, []])
		->and(results()['kill_no_uptime'])->toBe([false, []]);
});

test('the connection of a timed out or exited process is ended when its row is retired', function () {
	expect(results()['start_timed_out'])->toBe([true, ['KILL QUERY ID 9001', 'KILL CONNECTION 88']])
		->and(results()['start_exited'])->toBe([true, ['KILL QUERY ID 9001', 'KILL CONNECTION 88']])
		->and(results()['sweep'])->toBe(['KILL QUERY ID 9001', 'KILL CONNECTION 88']);
});

test('a row registered before the upgrade has no connection to end', function () {
	expect(results()['start_old_row'])->toBe([true, []]);
});

test('the timeout sweep signals a process that is still running and ends its connection', function () {
	[$kills, $log, $signaled] = results()['sweep_running'];

	expect($kills)->toBe(['KILL QUERY ID 9001', 'KILL CONNECTION 88'])
		->and($log)->toContain('Process killed due to timeout')
		->and($signaled)->toBeTrue();
});

test('the upgrade adds the connection and host name columns to the process table', function () {
	expect(results()['upgrade'])->toHaveCount(2)
		->and(results()['upgrade'][0][1])->toMatchArray(['name' => 'connection_id', 'NULL' => false, 'default' => '0'])
		->and(results()['upgrade'][1][1])->toMatchArray(['name' => 'hostname', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '']);
});
