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
 * A checked limiter definition.
 *
 * - fixed_window and sliding_window: at most "max" tokens per "window".
 * - token_bucket: up to "max" tokens at once, topped up by "refill".
 * - no_limit: only a name.
 */
final readonly class LimiterConfig {
	/**
	 * @param string      $name          Prefix of the storage key of every limiter built from this definition.
	 * @param Policy      $policy        How attempts are counted.
	 * @param int         $max           Tokens per window, or the bucket capacity.
	 * @param int         $windowSeconds Window length (window policies).
	 * @param Refill|null $refill        How the bucket fills (token bucket).
	 *
	 * @throws InvalidConfigurationException When the definition is incomplete.
	 */
	public function __construct(
		public string $name,
		public Policy $policy,
		public int $max = 1,
		public int $windowSeconds = 1,
		public ?Refill $refill = null,
	) {
		if ($name === '') {
			throw new InvalidConfigurationException('Every limiter needs a "name".');
		}

		if ($policy === Policy::NoLimit) {
			return;
		}

		if ($max < 1) {
			throw new InvalidConfigurationException(sprintf('The "%s" limiter must allow at least one token, not %d.', $name, $max));
		}

		if ($policy->usesWindows() && $windowSeconds < 1) {
			throw new InvalidConfigurationException(sprintf('The "%s" limiter needs a window of at least one second, not %d.', $name, $windowSeconds));
		}

		if ($policy === Policy::TokenBucket && $refill === null) {
			throw self::missingRefill($name);
		}
	}

	/**
	 * Build a definition from an array such as
	 * ['name' => 'login', 'policy' => 'sliding_window', 'max' => 5, 'window' => '15 minutes']
	 * or ['name' => 'api', 'policy' => 'token_bucket', 'max' => 10, 'refill' => ['every' => '1 minute', 'tokens' => 2]].
	 *
	 * @param array<string, mixed> $config The definition.
	 *
	 * @throws InvalidConfigurationException When the definition is incomplete.
	 *
	 * @return self
	 */
	public static function fromArray(array $config) : self {
		$name = $config['name'] ?? '';

		if (!is_string($name)) {
			throw new InvalidConfigurationException('Every limiter needs a "name".');
		}

		$policy = self::policy($name, $config['policy'] ?? '');

		if ($policy === Policy::NoLimit) {
			return new self($name, $policy);
		}

		$max = self::wholeNumber($config, 'max', sprintf('The "max" of the "%s" limiter must be a whole number.', $name));

		if ($policy === Policy::TokenBucket) {
			$refill = $config['refill'] ?? null;

			if (!is_array($refill) || !isset($refill['every'])) {
				throw self::missingRefill($name);
			}

			$tokens = self::wholeNumber($refill + ['tokens' => 1], 'tokens', sprintf('The refill "tokens" of the "%s" limiter must be a whole number.', $name));

			return new self($name, $policy, $max, refill: Refill::every($refill['every'], $tokens));
		}

		if (!isset($config['window'])) {
			throw new InvalidConfigurationException(sprintf('The "%s" limiter needs a "window".', $name));
		}

		return new self($name, $policy, $max, Interval::toSeconds($config['window']));
	}

	private static function policy(string $name, mixed $value) : Policy {
		if ($value instanceof Policy) {
			return $value;
		}

		$policy = is_string($value) ? Policy::tryFrom($value) : null;

		if ($policy === null) {
			$known = array_map(static fn (Policy $case) : string => $case->value, Policy::cases());
			$last  = array_pop($known);

			throw new InvalidConfigurationException(sprintf('The "%s" limiter has policy "%s", but only %s and %s exist.', $name, is_scalar($value) ? $value : get_debug_type($value), implode(', ', $known), $last));
		}

		return $policy;
	}

	/**
	 * @param array<string, mixed> $values  The array holding the value.
	 * @param string               $key     The entry to read.
	 * @param string               $message The complaint when it is not an integer.
	 */
	private static function wholeNumber(array $values, string $key, string $message) : int {
		$value = $values[$key] ?? null;

		if (!is_int($value)) {
			throw new InvalidConfigurationException($message);
		}

		return $value;
	}

	private static function missingRefill(string $name) : InvalidConfigurationException {
		return new InvalidConfigurationException(sprintf('The "%s" token bucket needs a "refill" with an "every".', $name));
	}
}
