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
 * cacti_run_lock() guards single-instance scripts (poller.php,
 * poller_recovery.php). It takes a flock() in the lock directory and, when
 * the collector has a database connection, also a GET_LOCK() named lock,
 * so a run that can only take one of them still excludes a run that holds
 * the other. Tampering refuses the run outright.
 */

declare(strict_types = 1);

use Cacti\Lock\Backend\FileBackend;
use Cacti\Lock\HeldLocks;
use Cacti\Lock\Key;
use Cacti\Tests\Helpers\Lock\NamedLockServer;

require_once dirname(__DIR__, 3) . '/include/global_constants.php';
require_once dirname(__DIR__, 3) . '/lib/poller.php';
require_once dirname(__DIR__, 2) . '/Helpers/Lock/Autoload.php';

beforeEach(function () {
	global $database_sessions;

	NamedLockServer::$owners = [];
	$this->name              = 'test.' . bin2hex(random_bytes(6));
	$this->base              = sys_get_temp_dir() . '/cacti-run-lock-' . bin2hex(random_bytes(6));
	$this->dir               = $this->base . '/locks';
	$this->path              = $this->dir . '/' . (new FileBackend($this->dir))->fileName(Key::named('cacti.run.' . $this->name));
	$this->sessions          = $database_sessions ?? [];
	$database_sessions       = [];
	$this->held              = [];
	mkdir($this->base, 0700);
});

afterEach(function () {
	global $database_sessions;

	foreach ($this->held as $held) {
		$held->release();
	}

	$database_sessions = $this->sessions;
	exec('rm -rf ' . escapeshellarg($this->base));
});

function run_lock(object $test, ?string $directory, ?PDO $connection = null) : HeldLocks|false|null {
	$result = cacti_run_lock($test->name, $directory, $connection);

	if ($result instanceof HeldLocks) {
		$test->held[] = $result;
	}

	return $result;
}

describe('with a usable lock directory', function () {
	test('with a database connection the run takes the file lock and the named lock', function () {
		$server = new NamedLockServer();
		$held   = run_lock($this, $this->dir, $server);

		expect($held)->toBeInstanceOf(HeldLocks::class)
			->and(count($held))->toBe(2)
			->and($held->isHeld())->toBeTrue()
			->and(is_file($this->path))->toBeTrue()
			->and($server->requests)->toBe([['cacti_main.cacti.run.' . $this->name, 0]])
			->and(run_lock($this, $this->dir, new NamedLockServer()))->toBeFalse();

		$held->release();

		expect(NamedLockServer::$owners)->toBe([])
			->and(run_lock($this, $this->dir, $server))->toBeInstanceOf(HeldLocks::class);
	});

	test('without a database connection the file lock stands alone', function () {
		$held = run_lock($this, $this->dir);

		expect(count($held))->toBe(1)
			->and(run_lock($this, $this->dir))->toBeFalse();
	});

	test('a named lock held elsewhere gives the file lock back and refuses the run', function () {
		$other = new NamedLockServer();
		$other->getLock('cacti_main.cacti.run.' . $this->name, 0);

		expect(run_lock($this, $this->dir, new NamedLockServer()))->toBeFalse()
			->and(count(run_lock($this, $this->dir)))->toBe(1);
	});

	test('a database that cannot lock leaves the file lock to guard the run', function () {
		$held = run_lock($this, $this->dir, new PDO('sqlite::memory:'));

		expect(count($held))->toBe(1)
			->and(run_lock($this, $this->dir))->toBeFalse();
	});

	test('the collector connection is used when none is given', function () {
		global $database_sessions, $database_hostname, $database_port, $database_default;

		$server            = new NamedLockServer();
		$database_sessions = ["$database_hostname:$database_port:$database_default" => $server, 'other:3306:x' => new NamedLockServer()];

		expect(cacti_run_lock_connection())->toBe($server)
			->and(count(run_lock($this, $this->dir)))->toBe(2)
			->and($server->requests)->toBe([['cacti_main.cacti.run.' . $this->name, 0]]);

		$database_sessions = ["$database_hostname:$database_port:$database_default" => 'not a connection'];

		expect(cacti_run_lock_connection())->toBeNull();
	});

	test('a named lock held by an install on another database does not refuse the run', function () {
		$other = new NamedLockServer();
		$other->getLock('cacti_other.cacti.run.' . $this->name, 0);

		expect(count(run_lock($this, $this->dir, new NamedLockServer())))->toBe(2);
	});
})->skipOnWindows();

describe('with an unusable lock directory', function () {
	test('a run whose lock directory is unusable still excludes a run holding the file lock, through the named lock', function () {
		$first = run_lock($this, $this->dir, new NamedLockServer());
		file_put_contents($this->base . '/blocked', 'a file');

		expect($first)->toBeInstanceOf(HeldLocks::class)
			->and(run_lock($this, $this->base . '/blocked/locks', new NamedLockServer()))->toBeFalse();
	});

	test('a run whose lock directory is unusable is guarded by the named lock alone', function () {
		file_put_contents($this->base . '/blocked', 'a file');
		$server = new NamedLockServer();
		$held   = run_lock($this, $this->base . '/blocked/locks', $server);

		expect(count($held))->toBe(1)
			->and($server->requests)->toBe([['cacti_main.cacti.run.' . $this->name, 0]])
			->and(run_lock($this, $this->base . '/blocked/locks', new NamedLockServer()))->toBeFalse();
	});

	test('a group-writable lock directory leaves the run to the named lock', function () {
		$server = new NamedLockServer();
		mkdir($this->dir, 0700);
		chmod($this->dir, 0770);

		expect(count(run_lock($this, $this->dir, $server)))->toBe(1)
			->and($server->requests)->toBe([['cacti_main.cacti.run.' . $this->name, 0]])
			->and(run_lock($this, $this->dir, new NamedLockServer()))->toBeFalse();
	});

	test('signs of tampering refuse the run without asking the database', function (Closure $tamper) {
		$server = new NamedLockServer();
		mkdir($this->dir, 0700);
		$tamper($this);

		expect(run_lock($this, $this->dir, $server))->toBeNull()
			->and($server->requests)->toBe([])
			->and(file_exists($this->base . '/target'))->toBeFalse();
	})->with([
		'link'     => static fn (object $test) : bool => symlink($test->base . '/target', $test->path),
		'writable' => static fn (object $test) : bool => chmod($test->dir, 0777),
	]);

	test('a run with neither a usable lock directory nor a database is refused', function () {
		file_put_contents($this->base . '/blocked', 'a file');

		expect(run_lock($this, $this->base . '/blocked/locks'))->toBeNull()
			->and(run_lock($this, $this->base . '/blocked/locks', new PDO('sqlite::memory:')))->toBeNull();
	});
})->skipOnWindows();

test('alerts are throttled per kind, so one kind cannot hold back another', function () {
	expect(cacti_run_lock_alert_setting('tamper', 'poller.1'))->toBe('run_lock_alert_tamper_poller.1')
		->and(cacti_run_lock_alert_setting('unusable', 'poller.1'))->toBe('run_lock_alert_unusable_poller.1')
		->and(cacti_run_lock_alert_setting('stuck', 'poller.1'))->toBe('run_lock_alert_stuck_poller.1');
});
