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
 * register_process_start(), which the cron scripts call before they work,
 * through the native database lock on a real MariaDB. Runs against the tree
 * staged by tests/tools/run_lock_integration.sh.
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
	$this->db->exec("DELETE FROM processes WHERE tasktype = 'lock-bdd'");
	$this->log = $this->root . '/log/cacti.log';
	file_put_contents($this->log, '');
});

function task_registration_start(string $root, int $hold) : LockProcess {
	return new LockProcess([PHP_BINARY, $root . '/tests/fixtures/Lock/register_task.php', (string) $hold], [], $root);
}

/**
 * @return list<int>
 */
function task_registration_pids(PDO $db) : array {
	return array_map(intval(...), $db->query("SELECT pid FROM processes WHERE tasktype = 'lock-bdd'")->fetchAll(PDO::FETCH_COLUMN));
}

afterEach(function () {
	LockProcess::stopAll();
});

test('a scheduled task that is already running is not started a second time', function () {
	// Given a task run that registered itself and is still working
	$first = task_registration_start($this->root, 30);
	expect($first->waitFor('ADMITTED'))->toBeTrue($first->output());

	// When the scheduler starts the same task again
	$second = task_registration_start($this->root, 0);

	// Then the second copy is refused and the registry still names the first
	expect($second->wait())->toBe(1)
		->and($second->output())->toContain('REFUSED')
		->and(task_registration_pids($this->db))->toBe([$first->pid()]);
});

test('a task whose previous run was killed is started again', function () {
	// Given a task run that was killed without unregistering
	$killed = task_registration_start($this->root, 60);
	expect($killed->waitFor('ADMITTED'))->toBeTrue($killed->output());
	$killed->kill();

	// When the scheduler starts the task again
	$next = task_registration_start($this->root, 1);

	// Then the stale registration is replaced, as before
	expect($next->waitFor('ADMITTED'))->toBeTrue($next->output())
		->and(task_registration_pids($this->db))->toBe([$next->pid()])
		->and(file_get_contents($this->log))->toContain('WARNING: Detected process that is exited and did not unregister first! (lock-bdd, master, 0');
});

test('copies of a task started at the same moment admit exactly one', function () {
	// Given nothing registered for the task
	// When six copies start together
	$copies = array_map(fn () : LockProcess => task_registration_start($this->root, 3), range(1, 6));

	foreach ($copies as $copy) {
		$copy->wait(60);
	}

	// Then exactly one of them ran
	expect(array_filter($copies, static fn (LockProcess $copy) : bool => str_contains($copy->output(), 'ADMITTED')))->toHaveCount(1);
});
