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
 * The real poller.php against a real MariaDB with the Cacti schema, staged by
 * tests/tools/run_lock_integration.sh (CACTI_LOCK_CACTI_ROOT). A separate
 * process holds the poller's run lock the way a still-running poller does.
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
	$this->db = new PDO(
		(string) getenv('CACTI_LOCK_CACTI_DSN'),
		$db['user'],
		$db['password'],
		[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
	);
	$this->db->exec("DELETE FROM settings WHERE name LIKE 'poller_lastrun%'");
	$this->db->exec('DELETE FROM poller_time');
	$this->db->exec("DELETE FROM settings WHERE name IN ('log_verbosity', 'poller_interval', 'cron_interval') OR name LIKE 'run_lock_alert_%'");
	file_put_contents($this->root . '/log/cacti.log', '');
	$this->lockEnv = ['CACTI_LOCK_FLOCK_DIR' => $this->cache . '/locks'];
});

function poller_overlap_lastrun(PDO $db) : ?string {
	$value = $db->query("SELECT value FROM settings WHERE name = 'poller_lastrun_1'")->fetchColumn();

	return $value === false ? null : (string) $value;
}

/**
 * Starts poller.php --force, as root or as the service user (uid 65534).
 */
function poller_overlap_run(string $root, bool $asServiceUser = false) : LockProcess {
	$user = $asServiceUser ? ['setpriv', '--reuid=65534', '--regid=65534', '--clear-groups'] : [];

	return new LockProcess([...$user, PHP_BINARY, $root . '/poller.php', '--force'], [], $root);
}

/**
 * Starts poller.php the way cron does, without --force.
 */
function poller_overlap_cron_start(string $root) : LockProcess {
	return new LockProcess([PHP_BINARY, $root . '/poller.php'], [], $root);
}

/**
 * Hands the staged cache directory to the service user, as a packaged
 * install does, and makes the log writable for it.
 */
function poller_overlap_service_owns_cache(object $test, bool $locksToo) : void {
	chown($test->cache, 65534);
	chown($test->cache . '/locks', $locksToo ? 65534 : 0);
	chmod($test->root . '/log/cacti.log', 0666);
}

function poller_overlap_root_owns_cache(object $test) : void {
	chown($test->cache, 0);
	chown($test->cache . '/locks', 0);

	foreach (glob($test->cache . '/locks/*') ?: [] as $file) {
		chown($file, 0);
	}
}

/**
 * A packaged layout: root owns the cache directory and the service user's
 * group can write to it, and the service user created its lock directory.
 */
function poller_overlap_group_writable_cache(object $test) : void {
	chown($test->cache, 0);
	chgrp($test->cache, 65534);
	chmod($test->cache, 0775);
	chown($test->cache . '/locks', 65534);
	chmod($test->root . '/log/cacti.log', 0666);
}

function poller_overlap_restore_cache(object $test) : void {
	chgrp($test->cache, 0);
	chmod($test->cache, 0755);
	poller_overlap_root_owns_cache($test);
}

/**
 * Starts a process that holds the poller's run lock in the staged lock
 * directory, as a still-running poller does, and waits until it holds it.
 */
function poller_overlap_hold_run_lock(object $test) : LockProcess {
	$running = LockProcess::holder('file', 'cacti.run.poller.1', 'try', 120, env: $test->lockEnv);
	expect($running->waitFor('ACQUIRED'))->toBeTrue($running->output());

	return $running;
}

/**
 * Starts a service-user (uid 65534) process that takes the run lock the way
 * a collector run does; the caller waits for ACQUIRED.
 */
function poller_overlap_service_user_run_lock(string $root) : LockProcess {
	return new LockProcess(['setpriv', '--reuid=65534', '--regid=65534', '--clear-groups', PHP_BINARY, $root . '/tests/fixtures/Lock/run_lock_holder.php', 'poller.1', '120'], [], $root);
}

afterEach(function () {
	LockProcess::stopAll();
});

test('a second poller run started by cron while one is running exits without collecting', function () {
	// Given a poller run for collector 1 that started ten seconds ago and is still running
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 10), ('log_verbosity', '3')");
	file_put_contents($this->root . '/log/cacti.log', '');
	$lastrun = poller_overlap_lastrun($this->db);
	$running = poller_overlap_hold_run_lock($this);

	// When cron starts poller.php again
	$second = poller_overlap_cron_start($this->root);
	$status = $second->wait(120);

	// Then the new run says so on standard error, leaves with status 0, records nothing and starts no collectors
	expect($status)->toBe(0)
		->and($second->errorOutput())->toContain('Poller[1] is still running from an earlier start, exiting without collecting')
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('NOTE: Poller[1] is still running from an earlier start, exiting without collecting')
		->and($second->output())->not->toContain('WARNING')
		->and(poller_overlap_lastrun($this->db))->toBe($lastrun)
		->and((int) $this->db->query('SELECT COUNT(*) FROM poller_time')->fetchColumn())->toBe(0)
		->and($running->running())->toBeTrue();
});

test('a cron start refused by a running poller logs nothing at the default verbosity', function () {
	// Given a running poller and the default log verbosity
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 10)");
	file_put_contents($this->root . '/log/cacti.log', '');
	$running = poller_overlap_hold_run_lock($this);

	// When cron starts poller.php again
	$second = poller_overlap_cron_start($this->root);

	// Then only standard error tells
	expect($second->wait(120))->toBe(0)
		->and($second->errorOutput())->toContain('Poller[1] is still running from an earlier start')
		->and(file_get_contents($this->root . '/log/cacti.log'))->not->toContain('still running from an earlier start');
});

test('a manual forced run while another run holds the lock fails visibly', function () {
	// Given a running poller and the default log verbosity
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 10)");
	file_put_contents($this->root . '/log/cacti.log', '');
	$lastrun = poller_overlap_lastrun($this->db);
	$running = poller_overlap_hold_run_lock($this);

	// When an administrator runs poller.php --force
	$manual = poller_overlap_run($this->root);
	$status = $manual->wait(120);

	// Then it exits with an error status, says why on standard error and in the log, and collects nothing
	expect($status)->toBe(1)
		->and($manual->errorOutput())->toContain('Poller[1] is still running from an earlier start, exiting without collecting')
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('Poller[1] is still running from an earlier start, exiting without collecting')
		->and(poller_overlap_lastrun($this->db))->toBe($lastrun);
});

test('a poller run after the lock directory became group-writable still collects, guarded by the database lock, and warns', function () {
	// Given a lock directory made group-writable, as by a recursive chmod g+w of the Cacti tree
	chmod($this->cache . '/locks', 0770);
	$before = time();

	try {
		// When poller.php starts
		$run    = poller_overlap_run($this->root);
		$status = $run->wait(240);
	} finally {
		chmod($this->cache . '/locks', 0700);
	}

	// Then it collects, says how to fix the directory and alerts the administrator
	expect($status)->toBe(0)
		->and((int) poller_overlap_lastrun($this->db))->toBeGreaterThanOrEqual($before)
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('ERROR: The run lock for poller.1 cannot use the lock directory ' . $this->cache . '/locks')
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('chmod g-w')
		->and($this->db->query("SELECT COUNT(*) FROM settings WHERE name = 'run_lock_alert_unusable_poller.1'")->fetchColumn())->toEqual(1);
});

test('an overlap within a cron interval of the last start stays quiet even with a short poller interval', function () {
	// Given one-minute polling run from a five-minute cron, with the last start four minutes ago
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 240), ('poller_interval', '60'), ('cron_interval', '300')");
	$running = poller_overlap_hold_run_lock($this);

	// When the scheduler starts poller.php
	$second = poller_overlap_run($this->root);
	$second->wait(120);

	// Then it is not reported as a stuck poller
	expect($second->output())->not->toContain('WARNING')
		->and((int) $this->db->query("SELECT COUNT(*) FROM settings WHERE name = 'run_lock_alert_stuck_poller.1'")->fetchColumn())->toBe(0);
});

test('intervals stored as zero are read as the five minutes the poller then runs on', function () {
	// Given poller and cron intervals stored as 0, and a last start seven minutes ago
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 420), ('poller_interval', '0'), ('cron_interval', '0')");
	$running = poller_overlap_hold_run_lock($this);

	// When the scheduler starts poller.php
	$second = poller_overlap_run($this->root);
	$second->wait(120);

	// Then the overlap is within two five-minute cycles and not reported as stuck
	expect($second->errorOutput())->toContain('Poller[1] is still running from an earlier start, exiting without collecting')
		->and($second->output())->not->toContain('WARNING: Poller[1] has not completed a start for')
		->and((int) $this->db->query("SELECT COUNT(*) FROM settings WHERE name = 'run_lock_alert_stuck_poller.1'")->fetchColumn())->toBe(0);

	// And an hour-old start on the same settings still is
	$this->db->exec("UPDATE settings SET value = UNIX_TIMESTAMP() - 3600 WHERE name = 'poller_lastrun_1'");
	$third = poller_overlap_run($this->root);
	$third->wait(120);

	expect($third->output())->toContain('WARNING: Poller[1] has not completed a start for');
});

test('a poller run that has blocked later starts for over two intervals is reported', function () {
	// Given a poller run that has been running far longer than its interval
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 3600)");
	$this->db->exec("DELETE FROM settings WHERE name = 'run_lock_alert_stuck_poller.1'");
	$running = poller_overlap_hold_run_lock($this);

	// When the scheduler starts poller.php, and again after an alert went out just under an hour ago
	$second = poller_overlap_run($this->root);
	$second->wait(120);
	$alerted = (int) $this->db->query("SELECT value FROM settings WHERE name = 'run_lock_alert_stuck_poller.1'")->fetchColumn();
	$recent  = time() - 3590;
	$this->db->exec("UPDATE settings SET value = '$recent' WHERE name = 'run_lock_alert_stuck_poller.1'");
	$third = poller_overlap_run($this->root);
	$third->wait(120);

	// Then both starts warn, the first alerts the administrator and the second does not
	expect($second->output())->toContain('WARNING: Poller[1] has not completed a start for')
		->and($third->output())->toContain('WARNING: Poller[1] has not completed a start for')
		->and($alerted)->toBeGreaterThanOrEqual(time() - 120)
		->and((int) $this->db->query("SELECT value FROM settings WHERE name = 'run_lock_alert_stuck_poller.1'")->fetchColumn())->toBe($recent);
});

test('a planted link in the lock directory stops the run and alerts the administrator', function () {
	// Given a link planted where the poller's lock file belongs
	$path = $this->cache . '/locks/' . (new Cacti\Lock\Backend\FileBackend($this->cache . '/locks'))->fileName(Cacti\Lock\Key::named('cacti.run.poller.1'));

	if (is_file($path) || is_link($path)) {
		unlink($path);
	}

	symlink('/tmp/cacti-planted-target', $path);

	try {
		// When the scheduler starts poller.php
		$run    = poller_overlap_run($this->root);
		$status = $run->wait(120);
	} finally {
		unlink($path);
	}

	// Then it stops with an error, follows nothing and alerts the administrator
	expect($status)->toBe(1)
		->and($run->output())->toContain('ERROR: Poller[1] could not take its run lock, exiting without collecting')
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('may have been tampered with')
		->and(file_exists('/tmp/cacti-planted-target'))->toBeFalse()
		->and(poller_overlap_lastrun($this->db))->toBeNull()
		->and($this->db->query("SELECT COUNT(*) FROM settings WHERE name = 'run_lock_alert_tamper_poller.1'")->fetchColumn())->toEqual(1);
});

test('a poller start refuses to collect when its lock directory is writable by others', function () {
	// Given a lock directory that other users can write to
	chmod($this->cache . '/locks', 0777);

	try {
		// When the scheduler starts poller.php
		$run    = poller_overlap_run($this->root);
		$status = $run->wait(120);
	} finally {
		chmod($this->cache . '/locks', 0700);
	}

	// Then it stops with an error instead of running unguarded
	expect($status)->toBe(1)
		->and($run->output())->toContain('ERROR: Poller[1] could not take its run lock')
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('is writable by others (mode 777)')
		->and(poller_overlap_lastrun($this->db))->toBeNull();
});

describe('as root, with runs as the service user', function () {
	test('a poller run after the lock directory was created by root still collects, guarded by a database lock, and warns the administrator', function () {
		// Given a lock directory a manual run as root left behind, which the service user cannot enter
		poller_overlap_service_owns_cache($this, false);
		$before = time();

		try {
			// When the scheduler starts poller.php as the service user
			$run    = poller_overlap_run($this->root, true);
			$status = $run->wait(240);
		} finally {
			poller_overlap_root_owns_cache($this);
		}

		// Then it collects, says how to fix the directory and alerts the administrator
		expect($status)->toBe(0)
			->and((int) poller_overlap_lastrun($this->db))->toBeGreaterThanOrEqual($before)
			->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('cannot use the lock directory ' . $this->cache . '/locks')
			->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('for example with chown to the user running the poller')
			->and($this->db->query("SELECT COUNT(*) FROM settings WHERE name = 'run_lock_alert_unusable_poller.1'")->fetchColumn())->toEqual(1);
	});

	test('a poller run guarded only by the database lock does not collect while another run on the same database holds it', function () {
		// Given the same unusable lock directory and a run holding the database lock
		poller_overlap_service_owns_cache($this, false);
		$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 10)");
		$lastrun = poller_overlap_lastrun($this->db);
		$running = LockProcess::holder('named', 'cacti.run.poller.1', 'try', 120, env: ['CACTI_LOCK_DB_DSN' => (string) getenv('CACTI_LOCK_CACTI_DSN')]);
		expect($running->waitFor('ACQUIRED'))->toBeTrue($running->output());

		try {
			// When the scheduler starts poller.php as the service user
			$second = poller_overlap_run($this->root, true);
			$status = $second->wait(120);
		} finally {
			poller_overlap_root_owns_cache($this);
		}

		// Then it leaves without collecting
		expect($status)->toBe(1)
			->and(poller_overlap_lastrun($this->db))->toBe($lastrun)
			->and((int) $this->db->query('SELECT COUNT(*) FROM poller_time')->fetchColumn())->toBe(0)
			->and($running->running())->toBeTrue();

		$running->kill();
	});

	test('a database lock held by an install on another database does not stop this poller', function () {
		// Given the same unusable lock directory and a lock of the same name taken through another database
		poller_overlap_service_owns_cache($this, false);
		$other  = LockProcess::holder('named', 'cacti.run.poller.1', 'try', 120);
		$before = time();
		expect($other->waitFor('ACQUIRED'))->toBeTrue($other->output());

		try {
			// When the scheduler starts poller.php as the service user
			$run    = poller_overlap_run($this->root, true);
			$status = $run->wait(240);
		} finally {
			poller_overlap_root_owns_cache($this);
		}

		// Then it collects
		expect($status)->toBe(0)
			->and((int) poller_overlap_lastrun($this->db))->toBeGreaterThanOrEqual($before)
			->and($other->running())->toBeTrue();

		$other->kill();
	});

	test('a manual run as root is refused while a service-user run holds the run lock', function () {
		// Given a service-user poller run that holds its run lock in its own lock directory
		poller_overlap_service_owns_cache($this, true);
		$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 10)");
		$lastrun = poller_overlap_lastrun($this->db);
		$running = poller_overlap_service_user_run_lock($this->root);

		try {
			expect($running->waitFor('ACQUIRED'))->toBeTrue($running->output());

			// When an administrator runs poller.php --force as root
			$manual = poller_overlap_run($this->root);
			$status = $manual->wait(120);
		} finally {
			$running->kill();
			poller_overlap_root_owns_cache($this);
		}

		// Then the root run leaves without collecting
		expect($status)->toBe(1)
			->and(poller_overlap_lastrun($this->db))->toBe($lastrun)
			->and((int) $this->db->query('SELECT COUNT(*) FROM poller_time')->fetchColumn())->toBe(0);
	});

	test('a manual run as root on a group-writable cache directory collects under the database lock instead of reporting tampering', function () {
		// Given a root-owned cache directory the service user's group can write to, holding the service user's lock directory
		poller_overlap_group_writable_cache($this);
		$before = time();

		try {
			// When an administrator runs poller.php --force as root
			$run    = poller_overlap_run($this->root);
			$status = $run->wait(240);
		} finally {
			poller_overlap_restore_cache($this);
		}

		// Then it collects, guarded by the database lock, and reports the directory as unusable rather than tampered with
		$log = (string) file_get_contents($this->root . '/log/cacti.log');

		expect($status)->toBe(0, $run->output())
			->and((int) poller_overlap_lastrun($this->db))->toBeGreaterThanOrEqual($before)
			->and($log)->toContain('cannot use the lock directory ' . $this->cache . '/locks')
			->and($log)->not->toContain('may have been tampered with')
			->and($this->db->query("SELECT COUNT(*) FROM settings WHERE name = 'run_lock_alert_tamper_poller.1'")->fetchColumn())->toEqual(0);
	});

	test('a manual run as root on a group-writable cache directory is still refused while a service-user run holds the run lock', function () {
		// Given the same layout and a service-user poller run holding its run lock
		poller_overlap_group_writable_cache($this);
		$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP() - 10)");
		$lastrun = poller_overlap_lastrun($this->db);
		$running = poller_overlap_service_user_run_lock($this->root);

		try {
			expect($running->waitFor('ACQUIRED'))->toBeTrue($running->output());

			// When an administrator runs poller.php --force as root
			$manual = poller_overlap_run($this->root);
			$status = $manual->wait(120);
		} finally {
			$running->kill();
			poller_overlap_restore_cache($this);
		}

		// Then the root run leaves without collecting
		expect($status)->toBe(1)
			->and(poller_overlap_lastrun($this->db))->toBe($lastrun)
			->and((int) $this->db->query('SELECT COUNT(*) FROM poller_time')->fetchColumn())->toBe(0);
	});
})->group('root')->skipOnWindows()->skip(fn () : bool => posix_geteuid() !== 0, 'Needs root to run as and give files to the service user');

test('a poller run collects normally when no other run is active', function () {
	// Given no poller run for collector 1
	$before = time();

	// When the scheduler starts poller.php
	$run    = poller_overlap_run($this->root);
	$status = $run->wait(240);

	// Then the run is recorded as the latest one
	expect($run->output())->not->toContain('still running from an earlier start')
		->and((int) poller_overlap_lastrun($this->db))->toBeGreaterThanOrEqual($before)
		->and($status)->toBe(0);
});

test('a poller run after a crashed run collects without waiting for any timeout', function () {
	// Given a poller run that was killed while it held the run lock
	$crashed = poller_overlap_hold_run_lock($this);
	$crashed->kill();
	$before = time();

	// When the scheduler starts poller.php
	$run = poller_overlap_run($this->root);
	$run->wait(240);

	// Then the new run is not refused and records itself
	expect($run->output())->not->toContain('still running from an earlier start')
		->and((int) poller_overlap_lastrun($this->db))->toBeGreaterThanOrEqual($before);
});

test('a poller run that starts too soon after the last one keeps its existing message', function () {
	// Given a poller run that finished a moment ago
	$this->db->exec("REPLACE INTO settings (name, value) VALUES ('poller_lastrun_1', UNIX_TIMESTAMP())");

	// When poller.php starts again without --force
	$second = new LockProcess([PHP_BINARY, $this->root . '/poller.php', '--debug'], [], $this->root);
	$second->wait(120);

	// Then it reports the interval check, as before the run lock existed
	expect($second->output())->toContain('is configured to run too often')
		->and($second->output())->not->toContain('still running from an earlier start');
});

test('a poller run that loses its only lock stops before it collects', function () {
	// Given a lock directory that leaves the database lock as the only guard,
	// and a database that drops that lock once the run has recorded its start
	chmod($this->cache . '/locks', 0770);
	$this->db->exec("CREATE TRIGGER lose_poller_lock AFTER INSERT ON settings FOR EACH ROW
		IF NEW.name = 'poller_lastrun_1' THEN SET @lost = RELEASE_LOCK(CONCAT(DATABASE(), '.cacti.run.poller.1')); END IF");

	try {
		// When poller.php starts
		$status = poller_overlap_run($this->root)->wait(240);
	} finally {
		$this->db->exec('DROP TRIGGER lose_poller_lock');
		chmod($this->cache . '/locks', 0700);
	}

	// Then it stops with an error and completes no collection cycle
	expect($status)->toBe(1)
		->and(file_get_contents($this->root . '/log/cacti.log'))->toContain('ERROR: The run lock for poller.1 was lost')
		->and(file_get_contents($this->root . '/log/cacti.log'))->not->toContain('SYSTEM STATS');
});
