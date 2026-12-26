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

use Cacti\Clock\Clock;
use Cacti\Clock\MockClock;

require_once CACTI_PATH_LIBRARY . '/CactiHealth.php';
require_once dirname(__DIR__, 2) . '/Helpers/FakeMySQLPDO.php';

beforeEach(function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config, $database_total_queries;

	$this->saved       = [$database_hostname, $database_port, $database_default, $database_sessions, $_SESSION, $config, $database_total_queries, Clock::get()];
	$database_hostname = 'health-fixture';
	$database_port     = 3306;
	$database_default  = 'health';
	$this->db          = new FakeMySQLPDO();
	$this->db->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
	$this->db->exec("INSERT INTO settings VALUES ('poller_interval','60')");
	$database_sessions["$database_hostname:$database_port:$database_default"] = $this->db;
	unset($_SESSION[SESS_USER_ID]);
	Clock::set(new MockClock('2026-01-01 12:00:00 UTC'));
	$this->health = CactiHealth::registry();
});

afterEach(function (): void {
	global $database_sessions, $database_hostname, $database_port, $database_default, $config, $database_total_queries;

	[$database_hostname, $database_port, $database_default, $database_sessions, $_SESSION, $config, $database_total_queries, $clock] = $this->saved;
	Clock::set($clock);
});

test('the poller check uses the local interval, including late and missed boundaries', function (?int $age, string $reason): void {
	$this->db->exec("INSERT INTO settings VALUES ('poller_lastrun_900','1')");

	if ($age !== null) {
		$this->db->prepare('INSERT INTO settings VALUES (?, ?)')->execute(['poller_lastrun_' . POLLER_ID, 1767268800 - $age]);
	}

	expect($this->health->probe('core.poller'))->toBe($reason);
})->with([[null, 'no_run'], [-1, 'clock_skew'], [0, 'current'], [119, 'current'], [120, 'late'], [179, 'late'], [180, 'missed']]);

test('a duplicate cannot replace its owner and unsupported results stay private', function (): void {
	$labels = ['due' => ['warning', 'Missed scheduled run', 'Review schedule']];
	$health = $this->health;

	expect($health->register('reports.daily', static fn (int $id) => $id === POLLER_ID ? 'due' : 'invalid', $labels))->toBeTrue()
		->and($health->register('reports.daily', static fn () => 'wrong', $labels))->toBeFalse()
		->and($health->probe('reports.daily'))->toBe('due')
		->and($health->probe('missing.probe'))->toBe('unavailable');

	foreach ([static fn () => 'private detail', static fn () => throw new Exception('private configuration')] as $i => $callback) {
		expect($health->register('reports.private' . $i, $callback, $labels))->toBeTrue()
			->and($health->probe('reports.private' . $i))->toBe('unavailable');
	}

	expect($health->probe('reports.daily'))->toBe('due');
});

test('registration rejects invalid scopes, reason catalogs and bounds', function (): void {
	$probe  = static fn () => 'due';
	$labels = ['due' => ['warning', 'Late']];

	foreach (['x', '.bad', 'core.foo', 'x.name.extra', 'bad key', "a.b\n", str_repeat('a', 33) . '.b'] as $id) {
		expect($this->health->register($id, $probe, $labels))->toBeFalse();
	}

	foreach ([[], ['timeout'              => ['warning', 'Late']], ['invalid value' => ['healthy', 'OK']], ['ok' => ['invalid', 'text']],
		['ok' => ['healthy', "\xFF"]], ['ok' => ['critical', 'Bad', "\x80"]], ['ok' => []], ['ok' => ['healthy', '']], ['ok' => ['critical', 'Summary', []]], ['ok' => ['healthy', str_repeat('a', 513)]]] as $bad) {
		expect($this->health->register('reports.invalid', $probe, $bad))->toBeFalse();
	}

	expect($this->health->register('reports.short', $probe, $labels, 0))->toBeFalse()
		->and($this->health->register('reports.long', $probe, $labels, 86401))->toBeFalse();

	for ($index = 0; $index < 14; $index++) {
		expect($this->health->register('reports.item' . $index, $probe, $labels, $index ? 1 : 86400))->toBeTrue();
	}

	expect($this->health->register('reports.excess', $probe, $labels))->toBeFalse();
});

test('a user session cannot run a collector check or refresh the snapshot', function (): void {
	$_SESSION[SESS_USER_ID] = 42;
	expect(fn () => $this->health->probe('core.poller'))->toThrow(RuntimeException::class, 'FORBIDDEN')
		->and(fn () => $this->health->refresh())->toThrow(RuntimeException::class, 'FORBIDDEN');
});

test('a refresh gives way to one that already holds the collector lock', function (): void {
	$other = (new Cacti\Lock\Locker(new Cacti\Lock\Backend\FileBackend(CACTI_PATH_CACHE . '/' . CactiHealth::LOCK_DIRECTORY)))->lock('health_' . POLLER_ID, null);

	expect($other->take())->toBe(Cacti\Lock\TakeOutcome::Taken);

	try {
		expect($this->health->refresh())->toBeFalse();
	} finally {
		$other->release();
	}
});

test('the health checks take Cacti\'s own lock, not an external library', function (): void {
	expect(file_get_contents(CACTI_PATH_LIBRARY . '/CactiHealth.php'))->not->toContain('Symfony');
});

test('unsupported and malformed transport health never imply a healthy queue', function (): void {
	require_once CACTI_PATH_LIBRARY . '/api_queue.php';

	$original = $GLOBALS['cacti_queue_transport_instances'] ?? null;

	try {
		$GLOBALS['cacti_queue_transport_instances'] = ['default' => $this->createStub(CactiQueueTransportInterface::class)];
		expect($this->health->probe('core.queue'))->toBe('unsupported');

		$transport = $this->createStubForIntersectionOfInterfaces([CactiQueueTransportInterface::class, CactiQueueAdminTransportInterface::class]);
		$transport->method('health')->willReturn(['counts' => false], ['counts' => ['dead' => -1]], ['counts' => ['dead' => 0]]);
		$GLOBALS['cacti_queue_transport_instances']['default'] = $transport;
		expect($this->health->probe('core.queue'))->toBe('unavailable')
			->and($this->health->probe('core.queue'))->toBe('unavailable')
			->and($this->health->probe('core.queue'))->toBe('operational');
	} finally {
		$GLOBALS['cacti_queue_transport_instances'] = $original;
	}
});
