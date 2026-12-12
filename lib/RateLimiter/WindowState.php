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
 * Hit counts per window for the fixed and sliding window policies.
 *
 * Windows are "intervalSeconds" long and aligned to "start", which is the
 * beginning of the current window (offset 0). Offset -1 is the previous
 * window, which a sliding window still partly counts. Positive offsets hold
 * hits booked for later windows.
 */
final readonly class WindowState implements LimiterState {
	/**
	 * @param string          $key             The limiter key.
	 * @param int             $intervalSeconds Window length.
	 * @param float           $start           Unix time the current window began.
	 * @param array<int, int> $counts          Hits keyed by window offset, sorted by offset.
	 */
	public function __construct(
		private string $key,
		public int $intervalSeconds,
		public float $start,
		public array $counts = [],
	) {
	}

	public static function fresh(string $key, int $intervalSeconds, float $now) : self {
		return new self($key, $intervalSeconds, $now);
	}

	#[\Override]
	public function key() : string {
		return $this->key;
	}

	public function count(int $offset) : int {
		return $this->counts[$offset] ?? 0;
	}

	public function windowStart(int $offset) : float {
		return $this->start + $offset * $this->intervalSeconds;
	}

	public function withHits(int $offset, int $hits) : self {
		$counts          = $this->counts;
		$counts[$offset] = $this->count($offset) + $hits;
		ksort($counts);

		return new self($this->key, $this->intervalSeconds, $this->start, $counts);
	}

	/**
	 * Take up to $hits off one window; a window left with none is dropped.
	 */
	public function withoutHits(int $offset, int $hits) : self {
		$counts = $this->counts;
		$left   = $this->count($offset) - $hits;

		if ($left > 0) {
			$counts[$offset] = $left;
		} else {
			unset($counts[$offset]);
		}

		return new self($this->key, $this->intervalSeconds, $this->start, $counts);
	}

	/**
	 * Move the current window forward so that it contains $now. Windows
	 * older than the new previous window are dropped.
	 *
	 * @param float $now Unix time.
	 *
	 * @return self
	 */
	public function advance(float $now) : self {
		$passed = (int) floor(($now - $this->start) / $this->intervalSeconds);

		if ($passed < 1) {
			return $this;
		}

		$counts = [];

		foreach ($this->counts as $offset => $hits) {
			if ($offset - $passed >= -1) {
				$counts[$offset - $passed] = $hits;
			}
		}

		return new self($this->key, $this->intervalSeconds, $this->windowStart($passed), $counts);
	}

	#[\Override]
	public function expiresAt() : float {
		if ($this->counts === []) {
			return $this->windowStart(1);
		}

		return $this->windowStart(array_key_last($this->counts) + 2);
	}

	#[\Override]
	public function toArray() : array {
		return ['interval' => $this->intervalSeconds, 'start' => $this->start, 'counts' => $this->counts];
	}

	/**
	 * @param string               $key  The limiter key.
	 * @param array<string, mixed> $data Output of toArray().
	 *
	 * @return self|null Null when the data does not describe a window.
	 */
	public static function fromArray(string $key, array $data) : ?self {
		$interval = $data['interval'] ?? null;
		$start    = $data['start'] ?? null;
		$counts   = $data['counts'] ?? null;

		if (!is_int($interval) || $interval < 1 || !is_float($start) && !is_int($start) || !is_array($counts)) {
			return null;
		}

		foreach ($counts as $offset => $hits) {
			if (!is_int($offset) || !is_int($hits) || $hits < 1) {
				return null;
			}
		}

		ksort($counts);

		return new self($key, $interval, $start, $counts);
	}
}
