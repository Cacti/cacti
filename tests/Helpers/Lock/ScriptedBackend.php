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

namespace Cacti\Tests\Helpers\Lock;

use Cacti\Lock\Capabilities;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\LockBackend;
use Cacti\Lock\Mode;
use Cacti\Lock\Wait;

/**
 * A backend whose answers the test sets, recording every call.
 */
final class ScriptedBackend implements LockBackend {
	/** @var list<string> */
	public array $calls = [];

	/** @var list<Lease|\Throwable|null> answers for successive claim() calls; null means held elsewhere */
	public array $claims = [];

	public Lease|\Throwable|null $renewal = null;

	public bool|\Throwable $released = true;

	public bool|\Throwable $holding = true;

	public ?float $claimTakes = null;

	public function __construct(private readonly Capabilities $capabilities, private readonly ?ManualClock $clock = null) {
	}

	#[\Override]
	public function capabilities() : Capabilities {
		return $this->capabilities;
	}

	#[\Override]
	public function claim(Key $key, Mode $mode, Wait $wait, ?float $lifetime) : ?Lease {
		$this->calls[] = sprintf('claim:%s:%s:%s', $mode->value, $wait->blocks ? 'wait' : 'no', $lifetime ?? 'none');

		if ($this->claimTakes !== null) {
			$this->clock?->advance($this->claimTakes);
		}

		$answer = array_shift($this->claims);

		if ($answer instanceof \Throwable) {
			throw $answer;
		}

		return $answer;
	}

	#[\Override]
	public function renew(Key $key, float $lifetime) : ?Lease {
		$this->calls[] = 'renew:' . $lifetime;

		if ($this->renewal instanceof \Throwable) {
			throw $this->renewal;
		}

		return $this->renewal;
	}

	#[\Override]
	public function release(Key $key) : bool {
		$this->calls[] = 'release';

		if ($this->released instanceof \Throwable) {
			throw $this->released;
		}

		return $this->released;
	}

	#[\Override]
	public function holds(Key $key) : bool {
		$this->calls[] = 'holds';

		if ($this->holding instanceof \Throwable) {
			throw $this->holding;
		}

		return $this->holding;
	}
}
