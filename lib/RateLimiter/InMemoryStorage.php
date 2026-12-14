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
 * Limiter state held in this process only. Suitable for tests and for
 * limits that need not survive the request.
 */
final class InMemoryStorage implements Storage {
	/** @var array<string, LimiterState> */
	private array $states = [];

	#[\Override]
	public function fetch(string $key) : ?LimiterState {
		return $this->states[$key] ?? null;
	}

	#[\Override]
	public function save(LimiterState $state) : void {
		$this->states[$state->key()] = $state;
	}

	#[\Override]
	public function delete(string $key) : void {
		unset($this->states[$key]);
	}

	#[\Override]
	public function withLock(string $key, \Closure $operation) : mixed {
		return $operation();
	}

	#[\Override]
	public function purgeExpired(float $now) : int {
		$before       = count($this->states);
		$this->states = array_filter($this->states, static fn (LimiterState $state) : bool => $state->expiresAt() > $now);

		return $before - count($this->states);
	}
}
