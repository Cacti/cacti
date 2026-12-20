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

declare(strict_types = 1);

namespace Cacti\Psr;

use DateInterval;
use DateTimeImmutable;
use JsonException;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Atomic JSON-backed PSR-16 SimpleCache implementation for Cacti.
 */
final class FileCache implements CacheInterface {
	private string $directory;
	private ?ClockInterface $clock;

	public function __construct(string $directory, ?ClockInterface $clock = null) {
		$this->directory = rtrim($directory, '/\\');
		$this->clock     = $clock;

		if (!is_dir($this->directory) && !mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
			throw new CacheInvalidArgumentException(sprintf("Unable to initialize cache directory '%s'.", $this->directory));
		}
	}

	public function get(string $key, mixed $default = null) : mixed {
		$path = $this->pathFor($key);

		if (!is_file($path)) {
			return $default;
		}

		$raw = file_get_contents($path);

		if ($raw === false) {
			return $default;
		}

		try {
			$entry = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			@unlink($path);

			return $default;
		}

		if (!is_array($entry) || !array_key_exists('value', $entry)) {
			return $default;
		}

		$expiresAt = $entry['expires_at'] ?? null;

		if (is_int($expiresAt) && $expiresAt <= $this->now()) {
			@unlink($path);

			return $default;
		}

		return $entry['value'];
	}

	public function set(string $key, mixed $value, int|DateInterval|null $ttl = null) : bool {
		$path      = $this->pathFor($key);
		$expiresAt = $this->computeExpiration($ttl);

		if ($expiresAt !== null && $expiresAt <= $this->now()) {
			return $this->delete($key);
		}

		try {
			$encoded = json_encode([
				'expires_at' => $expiresAt,
				'value'      => $value,
			], JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

			// JSON objects decode as arrays. Never serve a value with a different type.
			if (json_decode($encoded, true, 512, JSON_THROW_ON_ERROR)['value'] !== $value) {
				$this->delete($key);

				return false;
			}
		} catch (JsonException $e) {
			throw new CacheInvalidArgumentException('Cache value must be JSON-serializable: ' . $e->getMessage(), 0, $e);
		}

		$tmp = $path . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

		if (file_put_contents($tmp, $encoded, LOCK_EX) === false) {
			return false;
		}

		if (!@rename($tmp, $path)) {
			@unlink($tmp);

			return false;
		}

		return true;
	}

	public function delete(string $key) : bool {
		$path = $this->pathFor($key);

		return !is_file($path) || @unlink($path);
	}

	public function clear() : bool {
		$files = glob($this->directory . '/*.cache.json');

		if ($files === false) {
			return false;
		}

		$ok = true;

		foreach ($files as $file) {
			if (is_file($file) && !@unlink($file)) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * @param iterable<string> $keys
	 *
	 * @return iterable<string, mixed>
	 */
	public function getMultiple(iterable $keys, mixed $default = null) : iterable {
		$result = [];

		foreach ($keys as $key) {
			$result[$key] = $this->get($key, $default);
		}

		return $result;
	}

	/**
	 * @param iterable<string, mixed> $values
	 */
	public function setMultiple(iterable $values, int|DateInterval|null $ttl = null) : bool {
		$ok = true;

		foreach ($values as $key => $value) {
			if (!is_string($key)) {
				throw new CacheInvalidArgumentException('Cache keys must be strings.');
			}

			if (!$this->set($key, $value, $ttl)) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * @param iterable<string> $keys
	 */
	public function deleteMultiple(iterable $keys) : bool {
		$ok = true;

		foreach ($keys as $key) {
			if (!$this->delete($key)) {
				$ok = false;
			}
		}

		return $ok;
	}

	public function has(string $key) : bool {
		$sentinel = new \stdClass();

		return $this->get($key, $sentinel) !== $sentinel;
	}

	private function pathFor(string $key) : string {
		if ($key === '' || preg_match('/[{}()\/\\\\@:]/', $key) === 1) {
			throw new CacheInvalidArgumentException(sprintf("Invalid PSR-16 cache key '%s'.", $key));
		}

		return $this->directory . '/' . hash('sha256', $key) . '.cache.json';
	}

	private function computeExpiration(int|DateInterval|null $ttl) : ?int {
		if ($ttl === null) {
			return null;
		}

		$now = $this->now();

		if ($ttl instanceof DateInterval) {
			$base = DateTimeImmutable::createFromFormat('U', (string) $now);

			return $base !== false ? $base->add($ttl)->getTimestamp() : $now;
		}

		return $now + $ttl;
	}

	private function now() : int {
		return $this->clock !== null ? $this->clock->now()->getTimestamp() : time();
	}
}
