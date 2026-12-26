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
 * One lock contender, run as its own process by the lock integration and
 * behaviour tests.
 *
 *   php lock_holder.php BACKEND NAME MODE HOLD_SECONDS [LIFETIME]
 *
 * BACKEND is file, database or named. MODE is try (give up at once), wait
 * (wait until free) or extend (hold, extending every second). The process
 * prints ACQUIRED once it holds the lock, then RELEASED after HOLD_SECONDS;
 * or BUSY and exits 3 when the lock is held elsewhere; or ERROR and exits 4
 * when the backend refuses.
 *
 * Database backends read CACTI_LOCK_DB_DSN, CACTI_LOCK_DB_USER and
 * CACTI_LOCK_DB_PASSWORD_FILE; the file backend uses CACTI_LOCK_FLOCK_DIR.
 */

use Cacti\Lock\Backend\DatabaseBackend;
use Cacti\Lock\Backend\FileBackend;
use Cacti\Lock\Backend\NamedLockBackend;
use Cacti\Lock\Exception\LockError;
use Cacti\Lock\Locker;
use Cacti\Lock\Mode;
use Cacti\Lock\TakeOutcome;
use Cacti\Lock\Wait;

require_once dirname(__DIR__, 3) . '/include/vendor/autoload.php';

[, $backendName, $name, $mode, $hold] = $argv;
$lifetime                             = isset($argv[5]) ? (float) $argv[5] : null;

function lock_holder_pdo() : PDO {
	$password = trim((string) file_get_contents((string) getenv('CACTI_LOCK_DB_PASSWORD_FILE')));

	return new PDO((string) getenv('CACTI_LOCK_DB_DSN'), (string) getenv('CACTI_LOCK_DB_USER'), $password);
}

try {
	$backend = match ($backendName) {
		'file'     => new FileBackend((string) getenv('CACTI_LOCK_FLOCK_DIR')),
		'database' => new DatabaseBackend(lock_holder_pdo(), 'process_locks', 30.0),
		'named'    => new NamedLockBackend(lock_holder_pdo()),
	};
	$handle  = (new Locker($backend))->lock($name, $lifetime);
	$outcome = $handle->take(Mode::Exclusive, $mode === 'wait' ? Wait::yes() : Wait::no());
} catch (LockError $e) {
	print 'ERROR ' . get_class($e) . ': ' . $e->getMessage() . "\n";

	exit(4);
}

if ($outcome === TakeOutcome::HeldElsewhere) {
	print "BUSY\n";

	exit(3);
}

print "ACQUIRED\n";

$until  = microtime(true) + (float) $hold;
$extend = microtime(true) + 1.0;

while (microtime(true) < $until) {
	usleep(100000);

	if ($mode === 'extend' && microtime(true) >= $extend) {
		$handle->extend();
		$extend += 1.0;
	}
}

$handle->release();

print "RELEASED\n";
