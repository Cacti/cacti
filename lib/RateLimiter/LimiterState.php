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

/**
 * What a limiter keeps between requests for one key.
 */
interface LimiterState {
	/**
	 * @return string The limiter key this state belongs to.
	 */
	public function key() : string;

	/**
	 * @return float Unix time after which the state no longer affects any decision
	 *               and storage may discard it.
	 */
	public function expiresAt() : float;

	/**
	 * @return array<string, mixed> Plain data that the matching fromArray() reads back.
	 */
	public function toArray() : array;
}
