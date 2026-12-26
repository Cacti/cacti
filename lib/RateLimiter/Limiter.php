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

namespace Cacti\RateLimiter;

use Cacti\RateLimiter\Exception\BookingNotSupportedException;
use Cacti\RateLimiter\Exception\InvalidConfigurationException;
use Cacti\RateLimiter\Exception\StorageException;
use Cacti\RateLimiter\Exception\TokenCountException;
use Cacti\RateLimiter\Exception\WaitTooLongException;

/**
 * A limiter for one key.
 */
interface Limiter {
	/**
	 * Decide about an attempt that needs $tokens now. A refused attempt is
	 * not recorded. Zero tokens only reports the current standing.
	 *
	 * @param int $tokens Tokens the attempt needs.
	 *
	 * @throws TokenCountException When $tokens is negative or above the capacity.
	 * @throws StorageException    When the count cannot be read or written.
	 *
	 * @return Decision
	 */
	public function attempt(int $tokens = 1) : Decision;

	/**
	 * Set $tokens aside from the earliest moment they are free, which may lie
	 * ahead, and record that at once.
	 *
	 * @param int        $tokens  Tokens to set aside.
	 * @param float|null $maxWait The longest acceptable wait in seconds; null for
	 *                            any wait within the limiter's horizon of 64
	 *                            windows or refill periods.
	 *
	 * @throws WaitTooLongException          When the wait would be longer; nothing is recorded.
	 * @throws BookingNotSupportedException  When the limiter cannot book ahead.
	 * @throws InvalidConfigurationException When $maxWait is not a number.
	 * @throws TokenCountException           When $tokens is negative or above the capacity.
	 * @throws StorageException              When the count cannot be read or written.
	 *
	 * @return Booking
	 */
	public function book(int $tokens = 1, ?float $maxWait = null) : Booking;

	/**
	 * Give back tokens that an allowed attempt turned out not to need, for
	 * example because the work it guarded succeeded and should not count. A
	 * window limiter takes them off the current window, never below zero; a
	 * bucket gets them back, never above its capacity.
	 *
	 * @param int $tokens Tokens to give back.
	 *
	 * @throws TokenCountException When $tokens is negative or above the capacity.
	 * @throws StorageException    When the count cannot be read or written.
	 *
	 * @return void
	 */
	public function refund(int $tokens = 1) : void;

	/**
	 * Forget everything recorded for this key.
	 *
	 * @throws StorageException When the count cannot be removed.
	 *
	 * @return void
	 */
	public function clear() : void;
}
