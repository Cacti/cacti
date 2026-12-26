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

declare(strict_types = 1);

/*
 * The real poller_recovery.php, run as remote collector 2 of the staged tree
 * from tests/tools/run_lock_integration.sh.
 */

use Cacti\Tests\Helpers\Lock\LockProcess;
use Cacti\Tests\Helpers\Lock\TestDatabase;

require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';
require_once dirname(__DIR__, 2) . '/Helpers/Lock/Autoload.php';

beforeEach(function () {
	$this->root  = (string) getenv('CACTI_LOCK_CACTI_ROOT');
	$this->cache = (string) getenv('CACTI_LOCK_CACHE_PATH');

	if ($this->root === '' || TestDatabase::settings() === null) {
		test()->markTestSkipped('Needs the staged Cacti tree from tests/tools/run_lock_integration.sh');
	}

	$db       = TestDatabase::settings();
	$this->db = new PDO((string) getenv('CACTI_LOCK_CACTI_DSN'), $db['user'], $db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$this->db->exec("DELETE FROM settings WHERE name = 'recovery_pid'");
	$this->db->exec('DELETE FROM poller_output_boost');
	$this->lockEnv = ['CACTI_LOCK_FLOCK_DIR' => $this->cache . '/locks'];
	$this->log     = $this->root . '/log/cacti.log';
	file_put_contents($this->log, '');
});

function recovery_overlap_run(string $root) : LockProcess {
	return new LockProcess([PHP_BINARY, $root . '/poller_recovery.php'], ['CACTI_LOCK_POLLER_ID' => '2'], $root);
}

function recovery_overlap_pid(PDO $db) : ?string {
	$value = $db->query("SELECT value FROM settings WHERE name = 'recovery_pid'")->fetchColumn();

	return $value === false ? null : (string) $value;
}

/**
 * Starts a process that holds the recovery lock in the staged lock
 * directory, as a running recovery does, and waits until it holds it.
 */
function recovery_overlap_hold_lock(object $test) : LockProcess {
	$running = LockProcess::holder('file', 'cacti.run.recovery', 'try', 120, env: $test->lockEnv);
	expect($running->waitFor('ACQUIRED'))->toBeTrue($running->output());

	return $running;
}

afterEach(function () {
	LockProcess::stopAll();
});

test('a second recovery run started while one is running exits and leaves it alone', function () {
	// Given a recovery run that holds the recovery lock and recorded its pid
	$running = recovery_overlap_hold_lock($this);
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('recovery_pid', '" . $running->pid() . "')");

	// When recovery is started again
	$second = recovery_overlap_run($this->root);
	$status = $second->wait(120);

	// Then it reports the running pid and exits without touching the record
	expect($status)->toBe(1)
		->and(file_get_contents($this->log))->toContain('RECOVERY: Recovery process still running for Poller 2.  PID is ' . $running->pid())
		->and(recovery_overlap_pid($this->db))->toBe((string) $running->pid());
});

test('a pid left by a recovery run that died does not block the next run', function () {
	// Given a recorded recovery pid whose process has exited
	$dead = new LockProcess(['true']);
	$dead->wait();
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('recovery_pid', '" . $dead->pid() . "')");

	// When recovery is started
	$run = recovery_overlap_run($this->root);
	$run->wait(120);

	// Then it runs, and clears the record when it finishes
	expect(file_get_contents($this->log))->toContain('RECOVERY: No pid exists, starting recovery process')
		->and(file_get_contents($this->log))->not->toContain('Recovery process still running')
		->and(recovery_overlap_pid($this->db))->toBeNull();
});

test('a recovery run started while another holds the lock exits even before that run records its pid', function () {
	// Given a recovery run that holds the recovery lock but has not recorded a pid yet
	$running = recovery_overlap_hold_lock($this);

	// When recovery is started again
	$second = recovery_overlap_run($this->root);

	// Then it exits without starting
	expect($second->wait(120))->toBe(1)
		->and(file_get_contents($this->log))->toContain('RECOVERY: Recovery process still running for Poller 2')
		->and(file_get_contents($this->log))->not->toContain('starting recovery process');
});

test('a recovery run refuses to start when its lock directory is not safe', function () {
	// Given a lock directory that other users can write to
	chmod($this->cache . '/locks', 0777);

	try {
		// When recovery is started
		$run    = recovery_overlap_run($this->root);
		$status = $run->wait(120);
	} finally {
		chmod($this->cache . '/locks', 0700);
	}

	// Then it stops with an error and does not start recovering
	expect($status)->toBe(1)
		->and(file_get_contents($this->log))->toContain('RECOVERY ERROR: Unable to take the recovery lock for Poller 2, exiting')
		->and(file_get_contents($this->log))->not->toContain('starting recovery process');
});

test('a recovery run that loses its only lock stops before it sends anything and clears its own pid', function () {
	// Given a lock directory that leaves the database lock as the only guard,
	// and a database that drops that lock once the run has recorded its pid
	chmod($this->cache . '/locks', 0770);
	$this->db->exec("CREATE TRIGGER lose_recovery_lock AFTER INSERT ON settings FOR EACH ROW
		IF NEW.name = 'recovery_pid' THEN SET @lost = RELEASE_LOCK(CONCAT(DATABASE(), '.cacti.run.recovery')); END IF");

	try {
		// When recovery is started
		$status = recovery_overlap_run($this->root)->wait(120);
	} finally {
		$this->db->exec('DROP TRIGGER lose_recovery_lock');
		chmod($this->cache . '/locks', 0700);
	}

	// Then it stops with an error, sends no records and leaves no pid behind
	expect($status)->toBe(1)
		->and(file_get_contents($this->log))->toContain('RECOVERY: No pid exists, starting recovery process')
		->and(file_get_contents($this->log))->toContain('ERROR: The run lock for recovery was lost')
		->and(file_get_contents($this->log))->not->toContain('RECOVERY: Getting max_time')
		->and(recovery_overlap_pid($this->db))->toBeNull();
});
