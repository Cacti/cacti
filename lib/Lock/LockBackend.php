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

namespace Cacti\Lock;

use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockTampered;

/**
 * Where locks are kept. Cacti ships file, database row, database named lock
 * and in-memory backends; a plugin can add another (for example Redis) by
 * implementing this interface.
 *
 * A backend must let a key claim again what it already holds, and must
 * treat release() of something the key does not hold as a no-op.
 */
interface LockBackend {
	public function capabilities() : Capabilities;

	/**
	 * Tries to give $key the lock in $mode.
	 *
	 * A backend without the shared capability is only asked for exclusive
	 * locks, and one without the blocking capability is only asked not to
	 * wait. $lifetime is the requested lifetime in seconds (null for none);
	 * backends without the expiring capability ignore it.
	 *
	 * @throws LockBackendFailure when the storage fails or cannot be used
	 * @throws LockTampered       when the storage shows signs of tampering
	 *
	 * @return ?Lease The lease when the lock was taken, null when it is held elsewhere.
	 */
	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease;

	/**
	 * Gives a lock $key still holds a new lifetime of $lifetime seconds.
	 *
	 * @return ?Lease The new lease, or null when $key no longer holds the lock.
	 */
	public function renew(Key $key, float $lifetime) : ?Lease;

	/**
	 * Gives back what $key holds.
	 *
	 * @return bool True when $key held the lock.
	 */
	public function release(Key $key) : bool;

	public function holds(Key $key) : bool;
}
