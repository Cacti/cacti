<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

use Cacti\Lock\Backend\DatabaseBackend;
use Cacti\Lock\Locker;
use Cacti\Lock\LockHandle;
use Cacti\Lock\TakeOutcome;

/**
 * Short-lived, database-backed mutex for one Cacti process-registry key.
 *
 * The processes table remains the source of lifecycle, PID and timeout
 * information. This lock only serializes admission for one logical registry
 * row so two contenders cannot both observe an empty row and start.
 *
 * The lock is a row in the process_locks table with a TTL second lease, so
 * a holder that dies inside the admission window blocks that task for at
 * most TTL seconds.
 */
final class CactiProcessLock {
	public const string TABLE = 'process_locks';
	public const int TTL      = 30;

	private readonly LockHandle $handle;

	/**
	 * Callers written for the earlier signature may still pass the PDO
	 * connection as the fifth argument; it is not needed any more.
	 *
	 * @param Locker       $locker   The lock service.
	 * @param string       $tasktype The task type.
	 * @param string       $taskname The task name.
	 * @param int          $taskid   The task id.
	 * @param int|PDO|null $ttl      Seconds the lock lasts; anything but a number means the default.
	 */
	public function __construct(Locker $locker, string $tasktype, string $taskname, int $taskid, int|PDO|null $ttl = self::TTL) {
		$this->handle = $locker->lock(self::key($tasktype, $taskname, $taskid), is_int($ttl) ? $ttl : self::TTL);
	}

	/**
	 * Creates a lock stored in the process_locks table.
	 *
	 * @param PDO    $connection The database connection.
	 * @param string $tasktype   The task type.
	 * @param string $taskname   The task name.
	 * @param int    $taskid     The task id.
	 * @param int    $ttl        Seconds the lock lasts; longer tasks than the default 30 pass their own.
	 *
	 * @return self The lock.
	 */
	public static function fromPdo(PDO $connection, string $tasktype, string $taskname, int $taskid, int $ttl = self::TTL) : self {
		return new self(new Locker(new DatabaseBackend($connection, self::TABLE, $ttl)), $tasktype, $taskname, $taskid, $ttl);
	}

	public static function key(string $tasktype, string $taskname, int $taskid) : string {
		return 'cacti.process.' . hash('sha256', serialize([$tasktype, $taskname, $taskid]));
	}

	public function acquire() : bool {
		return $this->handle->take() === TakeOutcome::Taken;
	}

	public function release() : void {
		$this->handle->release();
	}
}
