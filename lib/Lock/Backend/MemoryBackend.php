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

namespace Cacti\Lock\Backend;

use Cacti\Clock\SystemClock;
use Cacti\Lock\Capabilities;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\LockBackend;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;
use Psr\Clock\ClockInterface;

/**
 * Locks that live in this PHP process only, with shared mode and lifetimes.
 * Useful in tests and wherever the lock API is wanted without shared state.
 */
final class MemoryBackend implements LockBackend {
	/** @var array<string, array{mode: Mode, holders: array<string, Lease>}> lock name => mode and token => lease */
	private array $locks = [];

	public function __construct(private readonly ClockInterface $clock = new SystemClock()) {
	}

	#[\Override]
	public function capabilities() : Capabilities {
		return new Capabilities(shared: true, expiring: true);
	}

	#[\Override]
	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease {
		$this->dropLapsed($key->name);

		$current = $this->locks[$key->name] ?? null;
		$others  = $current['holders'] ?? [];
		unset($others[$key->token]);

		if ($others !== [] && ($mode === Mode::Exclusive || ($current['mode'] ?? Mode::Exclusive) === Mode::Exclusive)) {
			return null;
		}

		$lease                   = $lifetime === null ? Lease::forever() : Lease::after($lifetime, $this->clock);
		$others[$key->token]     = $lease;
		$this->locks[$key->name] = ['mode' => $mode, 'holders' => $others];

		return $lease;
	}

	#[\Override]
	public function renew(Key $key, float $lifetime) : ?Lease {
		if (!$this->holds($key)) {
			return null;
		}

		$lease                                           = Lease::after($lifetime, $this->clock);
		$this->locks[$key->name]['holders'][$key->token] = $lease;

		return $lease;
	}

	#[\Override]
	public function release(Key $key) : bool {
		if (!$this->holds($key)) {
			return false;
		}

		unset($this->locks[$key->name]['holders'][$key->token]);

		return true;
	}

	#[\Override]
	public function holds(Key $key) : bool {
		$this->dropLapsed($key->name);

		return array_key_exists($key->token, $this->locks[$key->name]['holders'] ?? []);
	}

	/**
	 * Forgets holders whose lease has ended, and the lock once nobody is left.
	 */
	private function dropLapsed(string $name) : void {
		if (!isset($this->locks[$name])) {
			return;
		}

		$live = array_filter($this->locks[$name]['holders'], fn (Lease $lease) : bool => !$lease->hasLapsed($this->clock));

		if ($live === []) {
			unset($this->locks[$name]);
		} else {
			$this->locks[$name]['holders'] = $live;
		}
	}
}
