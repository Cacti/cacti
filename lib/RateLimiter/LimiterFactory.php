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
 * Builds the limiter of one key from one definition. The storage key is the
 * definition's name and the caller's key, joined by a colon.
 */
final readonly class LimiterFactory {
	public function __construct(
		public LimiterConfig $config,
		private Storage $storage,
		private Clock $clock = new SystemClock(),
	) {
	}

	/**
	 * @param array<string, mixed> $config See LimiterConfig::fromArray().
	 *
	 * @throws InvalidConfigurationException When the definition is incomplete.
	 */
	public static function fromArray(array $config, Storage $storage, Clock $clock = new SystemClock()) : self {
		return new self(LimiterConfig::fromArray($config), $storage, $clock);
	}

	public function forKey(string $key = '') : Limiter {
		$config = $this->config;
		$id     = $config->name . ':' . $key;

		/** @var Refill $refill LimiterConfig refuses a token bucket without one. */
		$refill = $config->refill;

		return match ($config->policy) {
			Policy::FixedWindow, Policy::SlidingWindow => new WindowLimiter($id, $config->max, $config->windowSeconds, $config->policy, $this->storage, $this->clock),
			Policy::TokenBucket                        => new TokenBucketLimiter($id, $config->max, $refill, $this->storage, $this->clock),
			Policy::NoLimit                            => new NoLimiter($this->clock),
		};
	}
}
