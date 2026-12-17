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

use Cacti\Lock\Backend\MemoryBackend;
use Cacti\Lock\Backoff;
use Cacti\Lock\Capabilities;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockExtendFailed;
use Cacti\Lock\Exception\LockLapsed;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Exception\LockReleaseFailed;
use Cacti\Lock\Exception\LockTampered;
use Cacti\Lock\HeldLocks;
use Cacti\Lock\Lease;
use Cacti\Lock\Locker;
use Cacti\Lock\LockHandle;
use Cacti\Lock\Mode;
use Cacti\Lock\TakeOutcome;
use Cacti\Lock\Wait;
use Cacti\Tests\Helpers\Lock\ManualClock;
use Cacti\Tests\Helpers\Lock\ScriptedBackend;

require_once dirname(__DIR__, 2) . '/Helpers/Lock/Autoload.php';

mutates(Locker::class, LockHandle::class, HeldLocks::class);

/**
 * @return array{LockHandle, ScriptedBackend, ManualClock}
 */
function handle_fixture(Capabilities $capabilities = new Capabilities(), ?float $lifetime = 30.0, bool $giveBackWhenDropped = true) : array {
	$clock   = new ManualClock();
	$backend = new ScriptedBackend($capabilities, $clock);
	$locker  = new Locker($backend, new Backoff(), $clock);

	return [$locker->lock('task', $lifetime, $giveBackWhenDropped), $backend, $clock];
}

/**
 * A handle on a 30-second lock that has been taken, with no lease end.
 *
 * @return array{LockHandle, ScriptedBackend, ManualClock}
 */
function held_handle_fixture(bool $giveBackWhenDropped = true) : array {
	[$handle, $backend, $clock] = handle_fixture(giveBackWhenDropped: $giveBackWhenDropped);
	$backend->claims            = [Lease::forever()];
	$handle->take();

	return [$handle, $backend, $clock];
}

describe('taking a lock', function () {
	test('a free lock is taken at once', function () {
		[$handle, $backend] = handle_fixture();
		$backend->claims    = [Lease::until(5030.0)];

		expect($handle->take())->toBe(TakeOutcome::Taken)
			->and($handle->name())->toBe('task')
			->and($backend->calls)->toBe(['claim:exclusive:no:30'])
			->and($handle->secondsLeft())->toBe(30.0)
			->and($handle->hasLapsed())->toBeFalse()
			->and($handle->isHeld())->toBeTrue();

		$handle->release();
	});

	test('a lock held elsewhere is reported, not thrown, and nothing waits', function () {
		[$handle, $backend, $clock] = handle_fixture();
		$backend->claims            = [null];

		expect($handle->take())->toBe(TakeOutcome::HeldElsewhere)
			->and($clock->pauses)->toBe([])
			->and($handle->isHeld())->toBeFalse()
			->and($handle->secondsLeft())->toBeNull()
			->and($handle->hasLapsed())->toBeFalse();
	});

	test('shared mode is asked for only where the backend shares', function () {
		[$sharing, $backend] = handle_fixture(new Capabilities(shared: true));
		$backend->claims     = [Lease::forever()];
		$sharing->take(Mode::Shared);

		[$plain, $other] = handle_fixture();
		$other->claims   = [Lease::forever()];
		$plain->take(Mode::Shared);

		expect($backend->calls)->toBe(['claim:shared:no:30'])
			->and($other->calls)->toBe(['claim:exclusive:no:30']);

		$sharing->release();
		$plain->release();
	});

	test('a lock without a lifetime asks for none', function () {
		[$handle, $backend] = handle_fixture(lifetime: null);
		$backend->claims    = [Lease::forever()];
		$handle->take();

		expect($backend->calls)->toBe(['claim:exclusive:no:none'])
			->and($handle->secondsLeft())->toBeNull();

		$handle->release();
	});

	test('a lease that lapsed while it was taken is given back and reported', function () {
		[$handle, $backend]  = handle_fixture();
		$backend->claims     = [Lease::until(5001.0)];
		$backend->claimTakes = 1.0;

		expect($handle->take(...))->toThrow(LockLapsed::class, 'The lock "task" lapsed before it could be used.')
			->and($backend->calls)->toBe(['claim:exclusive:no:30', 'release'])
			->and($handle->isHeld())->toBeFalse();
	});

	test('a lapse is still reported when giving the lock back fails', function () {
		[$handle, $backend] = handle_fixture();
		$backend->claims    = [Lease::until(5000.0)];
		$backend->released  = new RuntimeException('gone');

		expect($handle->take(...))->toThrow(LockLapsed::class);
	});

	test('backend errors while taking become backend failures', function () {
		[$handle, $backend] = handle_fixture();
		$cause              = new RuntimeException('disk full');
		$backend->claims    = [$cause];

		expect($handle->take(...))->toThrow(function (LockBackendFailure $e) use ($cause) {
			expect($e->getMessage())->toBe('The backend could not take the lock "task": disk full')
				->and($e->getCode())->toBe(0)
				->and($e->getPrevious())->toBe($cause);
		});
	});

	test('lock errors from the backend pass through unchanged', function () {
		[$handle, $backend] = handle_fixture();
		$tampered           = new LockTampered('planted link');
		$backend->claims    = [$tampered];

		expect($handle->take(...))->toThrow(fn (LockTampered $e) => expect($e)->toBe($tampered));
	});
});

describe('waiting for a lock', function () {
	test('waiting on a backend that cannot wait polls with growing pauses', function () {
		[$handle, $backend, $clock] = handle_fixture();
		$backend->claims            = [null, null, null, Lease::forever()];

		expect($handle->take(Mode::Exclusive, Wait::yes()))->toBe(TakeOutcome::Taken)
			->and($clock->pauses)->toBe([0.05, 0.1, 0.2])
			->and($backend->calls)->toBe(array_fill(0, 4, 'claim:exclusive:no:30'));

		$handle->release();
	});

	test('a waiting limit stops before the pause that would pass it', function () {
		[$handle, $backend, $clock] = handle_fixture();
		$backend->claims            = array_fill(0, 9, null);

		expect($handle->take(wait: Wait::yes(0.35)))->toBe(TakeOutcome::HeldElsewhere)
			->and($clock->pauses)->toBe([0.05, 0.1, 0.2])
			->and($backend->calls)->toHaveCount(4);
	});

	test('a pause that ends exactly at the limit is still taken', function () {
		[$handle, $backend, $clock] = handle_fixture();
		$backend->claims            = [null, null, Lease::forever()];

		expect($handle->take(wait: Wait::yes(0.15)))->toBe(TakeOutcome::Taken)
			->and($clock->pauses)->toBe([0.05, 0.1]);

		$handle->release();
	});

	test('a waiting limit counts whole milliseconds', function () {
		$clock           = new ManualClock();
		$backend         = new ScriptedBackend(new Capabilities(), $clock);
		$locker          = new Locker($backend, new Backoff(1, 1.0, 1), $clock);
		$backend->claims = array_fill(0, 2100, null);

		expect($locker->lock('task', null)->take(wait: Wait::yes(2.0)))->toBe(TakeOutcome::HeldElsewhere)
			->and($clock->pauses)->toHaveCount(2000);
	});

	test('a backend that can wait is asked to, unless there is a limit', function () {
		[$handle, $backend, $clock] = handle_fixture(new Capabilities(blocking: true));
		$backend->claims            = [Lease::forever(), null, Lease::forever()];

		expect($handle->take(wait: Wait::yes()))->toBe(TakeOutcome::Taken)
			->and($clock->pauses)->toBe([])
			->and($handle->release())->toBeTrue()
			->and($handle->take(wait: Wait::yes(1.0)))->toBe(TakeOutcome::Taken)
			->and($backend->calls)->toBe(['claim:exclusive:wait:30', 'release', 'claim:exclusive:no:30', 'claim:exclusive:no:30']);

		$handle->release();
	});

	test('a backend wait that gives up is reported as held elsewhere', function () {
		[$handle, $backend] = handle_fixture(new Capabilities(blocking: true));
		$backend->claims    = [null];

		expect($handle->take(wait: Wait::yes()))->toBe(TakeOutcome::HeldElsewhere)
			->and($backend->calls)->toHaveCount(1);
	});
});

describe('extending a lock', function () {
	test('extend renews the lease for the lock lifetime or a given one', function () {
		[$handle, $backend, $clock] = handle_fixture();
		$backend->claims            = [Lease::until(5030.0)];
		$handle->take();
		$clock->advance(20.0);

		$backend->renewal = Lease::until(5050.0);
		$handle->extend();
		expect($handle->secondsLeft())->toBe(30.0);

		$backend->renewal = Lease::until(5110.0);
		$handle->extend(90.0);

		expect($handle->secondsLeft())->toBe(90.0)
			->and($backend->calls)->toBe(['claim:exclusive:no:30', 'renew:30', 'renew:90']);

		$handle->release();
	});

	test('lifetimes below one second are allowed', function () {
		[$handle, $backend] = handle_fixture(lifetime: 0.5);
		$backend->claims    = [Lease::until(5000.5)];
		$handle->take();
		$backend->renewal = Lease::until(5000.25);

		$handle->extend(0.25);

		expect($handle->secondsLeft())->toBe(0.25)
			->and($backend->calls)->toBe(['claim:exclusive:no:0.5', 'renew:0.25']);

		$handle->release();
	});

	test('extend needs a lifetime, a positive one and a held lock', function () {
		[$forever] = handle_fixture(lifetime: null);
		[$timed]   = handle_fixture();

		expect($forever->extend(...))->toThrow(LockMisuse::class, 'The lock "task" has no lifetime to extend.')
			->and(fn () => $timed->extend(0.0))->toThrow(LockMisuse::class, 'A lock lifetime must be greater than zero seconds.')
			->and($timed->extend(...))->toThrow(LockExtendFailed::class, 'The lock "task" is not held, so it cannot be extended.');
	});

	test('a lock lost before extend is reported and forgotten', function () {
		[$handle, $backend] = held_handle_fixture();
		$backend->renewal   = null;

		expect($handle->extend(...))->toThrow(LockExtendFailed::class, 'The lock "task" was lost before it could be extended.')
			->and($handle->release())->toBeFalse();
	});

	test('backend errors while extending are extend failures, and the lock is kept', function () {
		[$handle, $backend] = held_handle_fixture();
		$cause              = new RuntimeException('down');
		$backend->renewal   = $cause;

		expect($handle->extend(...))->toThrow(function (LockExtendFailed $e) use ($cause) {
			expect($e->getMessage())->toBe('The backend could not extend the lock "task": down')
				->and($e->getCode())->toBe(0)
				->and($e->getPrevious())->toBe($cause);
		})
			->and($handle->release())->toBeTrue();
	});

	test('an extension that lapses at once is reported', function () {
		[$handle, $backend] = held_handle_fixture();
		$backend->renewal   = Lease::until(4000.0);

		expect($handle->extend(...))->toThrow(LockLapsed::class, 'The lock "task" lapsed before it could be used.');
	});
});

describe('releasing a lock', function () {
	test('release reports whether the backend still had the lock', function () {
		[$handle, $backend] = handle_fixture();

		expect($handle->release())->toBeFalse()
			->and($backend->calls)->toBe([]);

		$backend->claims   = [Lease::forever()];
		$handle->take();
		$backend->released = false;

		expect($handle->release())->toBeFalse()
			->and($handle->release())->toBeFalse()
			->and($backend->calls)->toBe(['claim:exclusive:no:30', 'release']);
	});

	test('backend errors while releasing are release failures', function () {
		[$handle, $backend] = held_handle_fixture();
		$cause              = new RuntimeException('down');
		$backend->released  = $cause;

		expect($handle->release(...))->toThrow(function (LockReleaseFailed $e) use ($cause) {
			expect($e->getMessage())->toBe('The backend could not release the lock "task": down')
				->and($e->getCode())->toBe(0)
				->and($e->getPrevious())->toBe($cause);
		});

		$backend->released = true;
		expect($handle->release())->toBeTrue();
	});
});

describe('checking a lock', function () {
	test('asking whether a lock is held only asks the backend while a lease exists', function () {
		[$handle, $backend] = handle_fixture();

		expect($handle->isHeld())->toBeFalse()
			->and($backend->calls)->toBe([]);

		$backend->claims  = [Lease::forever()];
		$handle->take();
		$backend->holding = false;

		expect($handle->isHeld())->toBeFalse();

		$backend->holding = new RuntimeException('down');

		expect($handle->isHeld(...))->toThrow(LockBackendFailure::class, 'The backend could not check the lock "task": down');

		$backend->holding = true;
		$handle->release();
	});

	test('a held lock whose lease has ended reports that it lapsed', function () {
		[$handle, $backend, $clock] = handle_fixture();
		$backend->claims            = [Lease::until(5010.0)];
		$handle->take();
		$clock->advance(20.0);

		expect($handle->hasLapsed())->toBeTrue()
			->and($handle->secondsLeft())->toBe(-10.0);

		$handle->release();
	});
});

describe('dropping a handle', function () {
	test('a held lock is given back when its handle is destroyed, unless told otherwise', function () {
		[$handle, $backend] = held_handle_fixture();
		unset($handle);

		[$kept, $other] = held_handle_fixture(giveBackWhenDropped: false);
		unset($kept);

		[$idle, $third] = handle_fixture();
		unset($idle);

		expect($backend->calls)->toBe(['claim:exclusive:no:30', 'release'])
			->and($other->calls)->toBe(['claim:exclusive:no:30'])
			->and($third->calls)->toBe([]);
	});

	test('a failure while a destroyed handle gives back its lock is not thrown', function () {
		[$handle, $backend] = held_handle_fixture();
		$backend->released  = new RuntimeException('down');

		unset($handle);

		expect($backend->calls)->toBe(['claim:exclusive:no:30', 'release']);
	});

	test('a lock from the locker gives itself back when destroyed by default', function () {
		$backend = new MemoryBackend();
		$handle  = (new Locker($backend))->lock('task', 60.0);
		$handle->take();
		unset($handle);

		$next = (new Locker($backend))->lock('task', 60.0);

		expect($next->take())->toBe(TakeOutcome::Taken);

		$next->release();
	});
});

describe('the locker', function () {
	test('a lifetime must be positive', function (float $lifetime) {
		(new Locker(new MemoryBackend()))->lock('task', $lifetime);
	})->with([0.0, -2.0])->throws(LockMisuse::class, 'A lock lifetime must be greater than zero seconds.');

	test('the locker defaults to the system clock and real pauses', function () {
		$backend = new MemoryBackend();
		$first   = (new Locker($backend))->lock('task', 90.0);

		expect($first->take())->toBe(TakeOutcome::Taken)
			->and($first->secondsLeft())->toBeGreaterThan(89.0)->toBeLessThanOrEqual(90.0);

		$blocked = (new Locker($backend, new Backoff(1, 1.0, 1)))->lock('task', 90.0);
		$start   = microtime(true);

		expect($blocked->take(wait: Wait::yes(0.003)))->toBe(TakeOutcome::HeldElsewhere)
			->and(microtime(true) - $start)->toBeGreaterThanOrEqual(0.003);

		$first->release();
	});
});

test('a set of held locks is released and checked as one', function () {
	$locker = new Locker(new MemoryBackend());
	$one    = $locker->lock('one', null);
	$two    = $locker->lock('two', null);
	$one->take();
	$two->take();
	$set = new HeldLocks($one, $two);

	expect($set)->toHaveCount(2)
		->and($set->isHeld())->toBeTrue();

	$two->release();

	expect($set->isHeld())->toBeFalse()
		->and($set->release())->toBeTrue()
		->and($one->isHeld())->toBeFalse()
		->and($set->release())->toBeFalse()
		->and((new HeldLocks())->isHeld())->toBeFalse();
});
