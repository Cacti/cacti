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

use Cacti\RateLimiter\Exception\InvalidConfigurationException;

/**
 * The stored count of a token bucket.
 *
 * "refilledAt" is the end of the last period that added tokens; the next
 * top-up happens one whole period after it. A negative token count is owed
 * to bookings made for the future.
 */
final readonly class BucketState implements LimiterState {
	/**
	 * @param string $key        The limiter key.
	 * @param int    $capacity   The most tokens the bucket holds.
	 * @param Refill $refill     How the bucket fills.
	 * @param int    $tokens     Tokens free now, negative while owed.
	 * @param float  $refilledAt Unix time the last period ended.
	 */
	public function __construct(
		private string $key,
		public int $capacity,
		public Refill $refill,
		public int $tokens,
		public float $refilledAt,
	) {
	}

	public static function fresh(string $key, int $capacity, Refill $refill, float $now) : self {
		return new self($key, $capacity, $refill, $capacity, $now);
	}

	#[\Override]
	public function key() : string {
		return $this->key;
	}

	public function withTokens(int $tokens) : self {
		return new self($this->key, $this->capacity, $this->refill, $tokens, $this->refilledAt);
	}

	/**
	 * Add the tokens of every period completed by $now, never above capacity.
	 *
	 * @param float $now Unix time.
	 *
	 * @return self
	 */
	public function topUp(float $now) : self {
		$periods = $this->refill->cyclesIn($now - $this->refilledAt);

		if ($periods === 0) {
			return $this;
		}

		return new self(
			$this->key,
			$this->capacity,
			$this->refill,
			min($this->capacity, $this->tokens + $periods * $this->refill->tokens),
			$this->refilledAt + $periods * $this->refill->everySeconds,
		);
	}

	#[\Override]
	public function expiresAt() : float {
		return $this->refilledAt + $this->refill->secondsUntil($this->capacity - $this->tokens);
	}

	#[\Override]
	public function toArray() : array {
		return ['capacity' => $this->capacity, 'every' => $this->refill->everySeconds, 'add' => $this->refill->tokens, 'tokens' => $this->tokens, 'refilled_at' => $this->refilledAt];
	}

	/**
	 * @param string               $key  The limiter key.
	 * @param array<string, mixed> $data Output of toArray().
	 *
	 * @return self|null Null when the data does not describe a bucket.
	 */
	public static function fromArray(string $key, array $data) : ?self {
		$capacity   = $data['capacity'] ?? null;
		$every      = $data['every'] ?? null;
		$add        = $data['add'] ?? null;
		$tokens     = $data['tokens'] ?? null;
		$refilledAt = $data['refilled_at'] ?? null;

		if (!is_int($capacity) || $capacity < 1 || !is_int($every) || !is_int($add) || !is_int($tokens) || $tokens > $capacity
			|| !is_float($refilledAt) && !is_int($refilledAt)) {
			return null;
		}

		try {
			$refill = new Refill($every, $add);
		} catch (InvalidConfigurationException) {
			return null;
		}

		return new self($key, $capacity, $refill, $tokens, $refilledAt);
	}
}
