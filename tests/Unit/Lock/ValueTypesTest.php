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

use Cacti\Lock\Backoff;
use Cacti\Lock\Capabilities;
use Cacti\Lock\Exception\LockBackendFailure;
use Cacti\Lock\Exception\LockError;
use Cacti\Lock\Exception\LockExtendFailed;
use Cacti\Lock\Exception\LockLapsed;
use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Exception\LockReleaseFailed;
use Cacti\Lock\Exception\LockTampered;
use Cacti\Lock\Key;
use Cacti\Lock\Lease;
use Cacti\Lock\Mode;
use Cacti\Lock\SystemClock;
use Cacti\Lock\TakeOutcome;
use Cacti\Lock\Wait;
use Cacti\Tests\Lock\ManualClock;

require_once dirname(__DIR__, 2) . '/Helpers/LockTestDoubles.php';

mutates(Key::class, Lease::class, Wait::class, Backoff::class, Capabilities::class, SystemClock::class);

test('a key names a lock and carries its own random token', function () {
	$one = Key::named('poller.1');
	$two = Key::named('poller.1');

	expect($one->name)->toBe('poller.1')
		->and($one->token)->toMatch('/^[0-9a-f]{32}$/')
		->and($one->token)->not->toBe($two->token);
});

test('a lock needs a name', function () {
	Key::named('');
})->throws(LockMisuse::class, 'A lock needs a name.');

test('a lease without an end never lapses', function () {
	$clock = new ManualClock();
	$lease = Lease::forever();
	$clock->advance(1e9);

	expect($lease->expiresAt)->toBeNull()
		->and($lease->secondsLeft($clock))->toBeNull()
		->and($lease->hasLapsed($clock))->toBeFalse();
});

test('a lease lapses at its end and not before', function () {
	$clock = new ManualClock(100.0);
	$lease = Lease::after(30.0, $clock);

	expect($lease->expiresAt)->toBe(130.0)
		->and($lease->secondsLeft($clock))->toBe(30.0)
		->and(Lease::until(130.0)->expiresAt)->toBe(130.0);

	$clock->advance(29.5);
	expect($lease->hasLapsed($clock))->toBeFalse()
		->and($lease->secondsLeft($clock))->toBe(0.5);

	$clock->advance(0.5);
	expect($lease->hasLapsed($clock))->toBeTrue();
});

test('waiting is either off or on, with an optional limit', function () {
	expect(Wait::no()->blocks)->toBeFalse()
		->and(Wait::no()->maxSeconds)->toBeNull()
		->and(Wait::yes()->blocks)->toBeTrue()
		->and(Wait::yes()->maxSeconds)->toBeNull()
		->and(Wait::yes(2.5)->maxSeconds)->toBe(2.5)
		->and(Wait::yes(0.001)->maxSeconds)->toBe(0.001);
});

test('a waiting limit must be positive', function (float $limit) {
	Wait::yes($limit);
})->with([0.0, -1.0])->throws(LockMisuse::class, 'A waiting limit must be greater than zero seconds.');

test('modes and outcomes have stable names', function () {
	expect(Mode::from('exclusive'))->toBe(Mode::Exclusive)
		->and(Mode::from('shared'))->toBe(Mode::Shared)
		->and(TakeOutcome::from('taken'))->toBe(TakeOutcome::Taken)
		->and(TakeOutcome::from('held-elsewhere'))->toBe(TakeOutcome::HeldElsewhere);
});

test('capabilities default to none', function () {
	$none = new Capabilities();
	$all  = new Capabilities(shared: true, blocking: true, expiring: true);

	expect([$none->shared, $none->blocking, $none->expiring])->toBe([false, false, false])
		->and([$all->shared, $all->blocking, $all->expiring])->toBe([true, true, true]);
});

test('the default back-off starts at 50 ms, doubles and stops growing at one second', function () {
	$backoff = new Backoff();

	expect(array_map($backoff->pauseMs(...), range(0, 6)))->toBe([50, 100, 200, 400, 800, 1000, 1000])
		->and($backoff->pauseMs(4000))->toBe(1000);
});

test('a custom back-off grows by its factor up to its cap', function () {
	expect(array_map((new Backoff(10, 3.0, 100))->pauseMs(...), [0, 1, 2, 3]))->toBe([10, 30, 90, 100])
		->and((new Backoff(1, 1.0, 1))->pauseMs(30))->toBe(1);
});

test('a back-off refuses settings that cannot work', function (array $arguments, string $message) {
	expect(fn () => new Backoff(...$arguments))->toThrow(LockMisuse::class, $message);
})->with([
	'no first pause'     => [[0], 'The first pause must be at least 1 ms.'],
	'shrinking pauses'   => [[50, 0.9], 'Pauses must not shrink.'],
	'cap below first'    => [[50, 2.0, 49], 'The longest pause must not be shorter than the first.'],
]);

test('every lock error shares one marker and its own meaning', function () {
	foreach ([LockBackendFailure::class, LockLapsed::class, LockReleaseFailed::class, LockExtendFailed::class, LockTampered::class] as $class) {
		expect(new $class('x'))->toBeInstanceOf(LockError::class)
			->and(new $class('x'))->toBeInstanceOf(RuntimeException::class);
	}

	expect(new LockMisuse('x'))->toBeInstanceOf(LockError::class)
		->and(new LockMisuse('x'))->toBeInstanceOf(InvalidArgumentException::class);
});

test('the system clock reads wall time', function () {
	$before = microtime(true);
	$now    = (new SystemClock())->now();

	expect($now)->toBeGreaterThanOrEqual($before)
		->and($now)->toBeLessThanOrEqual(microtime(true));
});
