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

use Cacti\RateLimiter\BucketState;
use Cacti\RateLimiter\CompoundLimiter;
use Cacti\RateLimiter\Exception\InvalidConfigurationException;
use Cacti\RateLimiter\Exception\WaitTooLongException;
use Cacti\RateLimiter\Exception\BookingNotSupportedException;
use Cacti\RateLimiter\Exception\TokenCountException;
use Cacti\RateLimiter\InMemoryStorage;
use Cacti\RateLimiter\Limiter;
use Cacti\RateLimiter\LimiterConfig;
use Cacti\RateLimiter\LimiterFactory;
use Cacti\RateLimiter\NoLimiter;
use Cacti\RateLimiter\Policy;
use Cacti\RateLimiter\Refill;
use Cacti\RateLimiter\Decision;
use Cacti\RateLimiter\Booking;
use Cacti\RateLimiter\StateCodec;
use Cacti\RateLimiter\Time;
use Cacti\RateLimiter\TokenBucketLimiter;
use Cacti\RateLimiter\WindowLimiter;
use Cacti\RateLimiter\WindowState;
use Cacti\Tests\Helpers\RateLimiter\ManualClock;

require_once dirname(__DIR__, 2) . '/Helpers/RateLimiter/ManualClock.php';

mutates(WindowLimiter::class, TokenBucketLimiter::class, NoLimiter::class, CompoundLimiter::class, LimiterFactory::class);

const T0 = 1_000_000.0;

// The Cacti test bootstrap installs an error handler that swallows warnings;
// these tests must fail on any, such as reading a property of the wrong state.
beforeEach(function () {
	set_error_handler(static function (int $severity, string $message) : never {
		throw new ErrorException($message, 0, $severity);
	});
});

afterEach(function () {
	restore_error_handler();
});

/** @return array{0: ?int, 1: float, 2: bool} */
function rl_summary(Decision $limit) : array {
	return [$limit->remaining(), Time::toFloat($limit->retryAt()), $limit->allowed()];
}

function rl_window(int $limit, int $interval, bool $sliding, ?InMemoryStorage $storage = null, ?ManualClock $clock = null) : WindowLimiter {
	return new WindowLimiter('k', $limit, $interval, $sliding ? Policy::SlidingWindow : Policy::FixedWindow, $storage ?? new InMemoryStorage(), $clock ?? new ManualClock(T0));
}

describe('fixed window', function () {
	beforeEach(function () {
		$this->clock   = new ManualClock(T0);
		$this->storage = new InMemoryStorage();
		$this->limiter = rl_window(3, 60, false, $this->storage, $this->clock);
	});

	it('accepts up to the limit and then rejects until the window ends', function () {
		expect(rl_summary($this->limiter->attempt()))->toBe([2, T0, true])
			->and(rl_summary($this->limiter->attempt()))->toBe([1, T0, true])
			->and(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 60, true])
			->and(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 60, false])
			->and($this->limiter->attempt()->capacity())->toBe(3);

		$this->clock->advance(59.5);

		expect($this->limiter->attempt()->allowed())->toBeFalse();

		$this->clock->advance(0.5);

		expect(rl_summary($this->limiter->attempt()))->toBe([2, T0 + 60, true]);
	});

	it('does not record a rejected hit', function () {
		$this->limiter->attempt(2);

		expect($this->limiter->attempt(2)->allowed())->toBeFalse()
			->and(rl_summary($this->limiter->attempt(1)))->toBe([0, T0 + 60, true]);
	});

	it('peeks without recording when asked for zero tokens', function () {
		expect(rl_summary($this->limiter->attempt(0)))->toBe([3, T0, true]);

		$this->limiter->attempt(3);

		expect(rl_summary($this->limiter->attempt(0)))->toBe([0, T0 + 60, true])
			->and($this->limiter->book(0)->startsAt())->toBe(T0 + 60)
			->and(rl_summary($this->limiter->attempt(0)))->toBe([0, T0 + 60, true]);
	});

	it('records nothing when asked about zero tokens', function () {
		$this->limiter->attempt(0);
		$this->limiter->book(0);

		expect($this->storage->fetch('k'))->toBeNull();
	});

	it('books no further ahead than its horizon, so its stored state stays small', function () {
		$booked = 0;

		for ($booking = 1; $booking <= 1_000; $booking++) {
			try {
				$this->limiter->book(3);
				$booked++;
			} catch (WaitTooLongException $e) {
				break;
			}
		}

		expect($booked)->toBe(WindowLimiter::HORIZON + 1)
			->and($e->getMessage())->toBe('The tokens would only be free in 3900 seconds; the caller allowed 3840.')
			->and(strlen(StateCodec::encode($this->storage->fetch('k'))))->toBeLessThan(2_048)
			->and(fn () => $this->limiter->book(3, 1_000_000.0))->toThrow(WaitTooLongException::class);
	});

	it('gives back tokens an attempt turned out not to need, never below zero', function () {
		$this->limiter->attempt(3);
		$this->limiter->refund();

		expect(rl_summary($this->limiter->attempt(0)))->toBe([1, T0, true]);

		$this->limiter->refund(3);

		expect($this->limiter->attempt(0)->remaining())->toBe(3)
			->and($this->storage->fetch('k')?->toArray()['counts'])->toBe([])
			->and(fn () => $this->limiter->refund(-1))->toThrow(TokenCountException::class);
	});

	it('books free tokens as allowed at once and says how long a refused booking would wait', function () {
		expect($this->limiter->book(2)->decision()->allowed())->toBeTrue();

		try {
			$this->limiter->book(2, 30.0);
			$this->fail('The wait exceeds the maximum.');
		} catch (WaitTooLongException $e) {
			expect($e->getMessage())->toBe('The tokens would only be free in 60 seconds; the caller allowed 30.')
				->and($e->decision()->allowed())->toBeFalse();
		}
	});

	it('rejects a request it could never satisfy', function () {
		expect(fn () => $this->limiter->attempt(4))->toThrow(TokenCountException::class, 'Asked for 4 tokens, but this limiter never holds more than 3.')
			->and(fn () => $this->limiter->book(-1))->toThrow(TokenCountException::class, 'A limiter cannot take a negative number of tokens (-1).');
	});

	it('books tokens in a later window and carries them forward', function () {
		expect($this->limiter->book(2)->startsAt())->toBe(T0);

		$later = $this->limiter->book(2);

		expect($later->startsAt())->toBe(T0 + 60)
			->and(rl_summary($later->decision()))->toBe([1, T0 + 60, false])
			->and($this->limiter->book(3)->startsAt())->toBe(T0 + 120);

		$this->clock->advance(60.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 180, true]);
	});

	it('refuses a booking that would wait longer than allowed and records nothing', function () {
		$this->limiter->attempt(2);

		try {
			$this->limiter->book(2, 30.0);
			$this->fail('The wait exceeds the maximum.');
		} catch (WaitTooLongException $e) {
			expect(rl_summary($e->decision()))->toBe([1, T0 + 60, false]);
		}

		expect($this->limiter->book(2, 60.0)->startsAt())->toBe(T0 + 60)
			->and($this->limiter->book(1, 0.0)->startsAt())->toBe(T0);
	});

	it('makes a sub-second wait a booking rather than an immediate allowance', function () {
		$this->limiter->attempt(3);
		$this->clock->advance(59.5);

		$reservation = $this->limiter->book();

		expect($reservation->startsAt())->toBe(T0 + 60)
			->and($reservation->decision()->allowed())->toBeFalse();
	});

	it('decides as of the window start when this clock is behind the node that started the window', function () {
		$this->limiter->attempt();
		$this->clock->advance(-0.5);

		expect(rl_summary($this->limiter->attempt()))->toBe([1, T0, true]);
	});

	it('forgets bookings once their windows have passed', function () {
		$this->limiter->book(3);
		$this->limiter->book(3);

		$this->clock->advance(1_000.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([2, T0 + 1_000, true]);
	});

	it('starts over after clear()', function () {
		$this->limiter->attempt(3);
		$this->limiter->clear();

		expect($this->storage->fetch('k'))->toBeNull()
			->and($this->limiter->attempt()->allowed())->toBeTrue();
	});

	it('stores state that expires one window after the last hit', function () {
		$this->limiter->attempt(3);

		expect($this->storage->fetch('k')?->expiresAt())->toBe(T0 + 120);
	});

	it('ignores stored state written for another interval or policy', function () {
		$this->storage->save(WindowState::fresh('k', 30, T0)->withHits(0, 3));

		expect($this->limiter->attempt()->allowed())->toBeTrue();

		$this->storage->save(BucketState::fresh('k', 3, new Refill(60), T0)->withTokens(0));

		expect(rl_summary($this->limiter->attempt()))->toBe([2, T0, true]);
	});
});

describe('sliding window', function () {
	beforeEach(function () {
		$this->clock   = new ManualClock(T0);
		$this->storage = new InMemoryStorage();
		$this->limiter = rl_window(4, 100, true, $this->storage, $this->clock);
	});

	it('weights the previous window by the part of it still inside the interval', function () {
		$this->limiter->attempt(4);

		expect(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 125, false]);

		$this->clock->advance(100.0);

		expect($this->limiter->attempt()->allowed())->toBeFalse();

		$this->clock->advance(25.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 150, true]);
	});

	it('frees tokens gradually as the previous window fades', function () {
		$this->limiter->attempt(4);
		$this->clock->advance(150.0);

		expect(rl_summary($this->limiter->attempt(0)))->toBe([2, T0 + 150, true])
			->and(rl_summary($this->limiter->attempt(2)))->toBe([0, T0 + 175, true])
			->and($this->limiter->attempt()->allowed())->toBeFalse();
	});

	it('tells when the last token taken will be back', function () {
		$this->limiter->attempt(3);

		expect(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 125, true]);
	});

	it('gives back tokens from the current window only', function () {
		$this->limiter->attempt(4);
		$this->clock->advance(100.0);
		$this->limiter->refund(2);

		expect($this->limiter->attempt(0)->remaining())->toBe(0)
			->and($this->storage->fetch('k')?->toArray()['counts'])->toBe([-1 => 4]);
	});

	it('rounds the remaining tokens down while the previous window fades', function () {
		$this->limiter->attempt(3);
		$this->clock->advance(150.0);

		expect($this->limiter->attempt(0)->remaining())->toBe(2);
	});

	it('reports no remaining tokens, not a negative count, when bookings overfill a window', function () {
		$this->limiter->attempt(4);
		$this->limiter->book(4);
		$this->clock->advance(100.0);

		expect($this->limiter->attempt(0)->remaining())->toBe(0);
	});

	it('does not over-count the previous window when this clock is behind the window start', function () {
		$this->limiter->attempt(2);
		$this->clock->advance(100.0);
		$this->limiter->attempt();
		$this->clock->advance(-1.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 150, true]);
	});

	it('forgets windows older than the previous one', function () {
		$this->limiter->attempt(4);
		$this->clock->advance(200.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([3, T0 + 200, true]);
	});

	it('books later windows once the previous hits have faded', function () {
		$this->limiter->attempt(4);

		expect($this->limiter->book(4)->startsAt())->toBe(T0 + 200)
			->and($this->limiter->book(1)->startsAt())->toBe(T0 + 225)
			->and($this->storage->fetch('k')?->expiresAt())->toBe(T0 + 400);
	});

	it('refuses a booking beyond the maximum wait', function () {
		$this->limiter->attempt(4);

		expect(fn () => $this->limiter->book(1, 10.0))->toThrow(WaitTooLongException::class)
			->and($this->limiter->book(1, 125.0)->startsAt())->toBe(T0 + 125);
	});
});

describe('token bucket', function () {
	beforeEach(function () {
		$this->clock   = new ManualClock(T0);
		$this->storage = new InMemoryStorage();
		$this->limiter = new TokenBucketLimiter('b', 5, new Refill(10, 1), $this->storage, $this->clock);
	});

	it('allows a burst and then one token per refill interval', function () {
		expect(rl_summary($this->limiter->attempt(4)))->toBe([1, T0, true])
			->and(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 10, true])
			->and(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 10, false])
			->and($this->limiter->attempt()->capacity())->toBe(5);

		$this->clock->advance(10.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([0, T0 + 20, true]);

		$this->clock->advance(25.0);

		expect(rl_summary($this->limiter->attempt(0)))->toBe([2, T0 + 35, true]);

		$this->clock->advance(1_000.0);

		expect($this->limiter->attempt(0)->remaining())->toBe(5);
	});

	it('neither allows nor records an attempt whose token is less than a second away', function () {
		$this->limiter->attempt(5);
		$this->clock->advance(9.5);

		expect($this->limiter->attempt()->allowed())->toBeFalse();

		$this->clock->advance(0.5);

		expect($this->limiter->attempt()->allowed())->toBeTrue();
	});

	it('makes a sub-second wait a booking rather than an immediate allowance', function () {
		$this->limiter->attempt(5);
		$this->clock->advance(9.5);

		$reservation = $this->limiter->book();

		expect($reservation->startsAt())->toBe(T0 + 10)
			->and($reservation->decision()->allowed())->toBeFalse();
	});

	it('decides as of the anchor when this clock is behind the node that refilled the bucket', function () {
		$this->limiter->attempt();
		$this->clock->advance(-1.0);

		expect(rl_summary($this->limiter->attempt()))->toBe([3, T0, true]);
	});

	it('records nothing when asked about zero tokens', function () {
		$this->limiter->attempt(0);

		expect($this->limiter->book(0)->decision()->allowed())->toBeTrue()
			->and($this->storage->fetch('b'))->toBeNull()
			->and(fn () => $this->limiter->book(6))->toThrow(TokenCountException::class);
	});

	it('says how long a refused booking would wait', function () {
		$this->limiter->attempt(5);

		try {
			$this->limiter->book(2, 15.0);
			$this->fail('The wait exceeds the maximum.');
		} catch (WaitTooLongException $e) {
			expect($e->getMessage())->toBe('The tokens would only be free in 20 seconds; the caller allowed 15.')
				->and($e->decision()->allowed())->toBeFalse();
		}
	});

	it('books no further ahead than its horizon of refill periods', function () {
		$this->limiter->attempt(5);
		$booked = 0;

		for ($booking = 1; $booking <= 1_000; $booking++) {
			try {
				$this->limiter->book(5);
				$booked++;
			} catch (WaitTooLongException) {
				break;
			}
		}

		expect($booked)->toBe(12)
			->and($this->storage->fetch('b')?->toArray()['tokens'])->toBe(-60);
	});

	it('gives back tokens up to its capacity', function () {
		$this->limiter->attempt(3);
		$this->limiter->refund(2);

		expect($this->limiter->attempt(0)->remaining())->toBe(4);

		$this->limiter->refund(5);

		expect($this->limiter->attempt(0)->remaining())->toBe(5)
			->and(fn () => $this->limiter->refund(6))->toThrow(TokenCountException::class);
	});

	it('books tokens that are free at once from now', function () {
		$booking = $this->limiter->book(2);

		expect($booking->startsAt())->toBe(T0)
			->and(rl_summary($booking->decision()))->toBe([3, T0, true]);
	});

	it('keeps a stored bucket whose refill equals its own', function () {
		$this->storage->save(BucketState::fresh('b', 5, new Refill(10, 1), T0)->withTokens(0));

		expect($this->limiter->attempt()->allowed())->toBeFalse();
	});

	it('refills several tokens per interval', function () {
		$limiter = new TokenBucketLimiter('p', 10, new Refill(60, 5), $this->storage, $this->clock);
		$limiter->attempt(10);
		$this->clock->advance(60.0);

		expect($limiter->attempt(0)->remaining())->toBe(5);
	});

	it('books future tokens and queues later bookings behind them', function () {
		$this->limiter->attempt(5);

		$first = $this->limiter->book(3);

		expect($first->startsAt())->toBe(T0 + 30)
			->and(rl_summary($first->decision()))->toBe([0, T0 + 30, false])
			->and($this->limiter->book(1)->startsAt())->toBe(T0 + 40)
			->and($this->storage->fetch('b')?->expiresAt())->toBe(T0 + 90);
	});

	it('refuses a booking beyond the maximum wait and records nothing', function () {
		$this->limiter->attempt(5);

		expect(fn () => $this->limiter->book(2, 15.0))->toThrow(WaitTooLongException::class)
			->and($this->limiter->book(1, 10.0)->startsAt())->toBe(T0 + 10)
			->and($this->limiter->attempt(0)->remaining())->toBe(0);
	});

	it('peeks at when the next token arrives', function () {
		$this->limiter->attempt(5);

		expect($this->limiter->book(0)->startsAt())->toBe(T0 + 10)
			->and(rl_summary($this->limiter->attempt(0)))->toBe([0, T0 + 10, true]);
	});

	it('rejects more tokens than the burst', function () {
		expect(fn () => $this->limiter->attempt(6))->toThrow(TokenCountException::class, 'Asked for 6 tokens, but this limiter never holds more than 5.')
			->and(fn () => $this->limiter->attempt(-2))->toThrow(TokenCountException::class);
	});

	it('starts over after clear() and ignores state for another bucket shape', function () {
		$this->limiter->attempt(5);
		$this->limiter->clear();

		expect($this->limiter->attempt(0)->remaining())->toBe(5);

		$this->storage->save(BucketState::fresh('b', 9, new Refill(10, 1), T0)->withTokens(0));

		expect($this->limiter->attempt(0)->remaining())->toBe(5);

		$this->storage->save(BucketState::fresh('b', 5, new Refill(20, 1), T0)->withTokens(0));

		expect($this->limiter->attempt(0)->remaining())->toBe(5);

		$this->storage->save(BucketState::fresh('b', 5, new Refill(10, 2), T0)->withTokens(0));

		expect($this->limiter->attempt(0)->remaining())->toBe(5);

		$this->storage->save(WindowState::fresh('b', 10, T0));

		expect($this->limiter->attempt(0)->remaining())->toBe(5);
	});
});

describe('no limit', function () {
	it('accepts everything and records nothing', function () {
		$clock   = new ManualClock(T0);
		$limiter = new NoLimiter($clock);

		expect(rl_summary($limiter->attempt(1_000)))->toBe([null, T0, true])
			->and($limiter->attempt()->capacity())->toBeNull()
			->and($limiter->book(5, 0.0)->startsAt())->toBe(T0)
			->and($limiter->book()->decision()->allowed())->toBeTrue();

		$limiter->clear();
		$limiter->refund(5);
		expect((new NoLimiter())->attempt()->allowed())->toBeTrue();
	});
});

describe('compound limiter', function () {
	beforeEach(function () {
		$this->clock   = new ManualClock(T0);
		$this->storage = new InMemoryStorage();
		$this->wide    = new WindowLimiter('wide', 5, 60, Policy::FixedWindow, $this->storage, $this->clock);
		$this->narrow  = new WindowLimiter('narrow', 2, 30, Policy::FixedWindow, $this->storage, $this->clock);
	});

	it('accepts only while every limiter accepts and charges all of them', function () {
		$limiter = new CompoundLimiter($this->wide, $this->narrow);

		expect(rl_summary($limiter->attempt()))->toBe([1, T0, true])
			->and(rl_summary($limiter->attempt()))->toBe([0, T0 + 30, true])
			->and(rl_summary($limiter->attempt()))->toBe([0, T0 + 30, false])
			->and($this->wide->attempt(0)->remaining())->toBe(2);
	});

	it('reports the latest retry time among the limiters that reject', function () {
		$long  = new WindowLimiter('long', 1, 90, Policy::FixedWindow, $this->storage, $this->clock);
		$short = new WindowLimiter('short', 1, 30, Policy::FixedWindow, $this->storage, $this->clock);
		$long->attempt();
		$short->attempt();

		expect(rl_summary((new CompoundLimiter($short, $long))->attempt()))->toBe([0, T0 + 90, false])
			->and(rl_summary((new CompoundLimiter($long, $short))->attempt()))->toBe([0, T0 + 90, false])
			->and(rl_summary((new CompoundLimiter($this->wide, $long))->attempt()))->toBe([0, T0 + 90, false])
			->and(rl_summary((new CompoundLimiter($long, $this->wide))->attempt()))->toBe([0, T0 + 90, false]);
	});

	it('reports the fewest remaining tokens, then the later retry, among accepting limiters', function () {
		$a = new WindowLimiter('a', 3, 90, Policy::FixedWindow, $this->storage, $this->clock);
		$b = new WindowLimiter('b', 3, 30, Policy::FixedWindow, $this->storage, $this->clock);

		expect(rl_summary((new CompoundLimiter($b, $a))->attempt(3)))->toBe([0, T0 + 90, true])
			->and(rl_summary((new CompoundLimiter($this->narrow, $this->wide))->attempt()))->toBe([1, T0, true])
			->and(rl_summary((new CompoundLimiter($this->wide, $this->narrow))->attempt()))->toBe([0, T0 + 30, true]);
	});

	it('prefers a rejection to an acceptance with a later retry time', function () {
		$used  = new WindowLimiter('used', 1, 30, Policy::FixedWindow, $this->storage, $this->clock);
		$fresh = new WindowLimiter('fresh', 1, 90, Policy::FixedWindow, $this->storage, $this->clock);
		$used->attempt();

		expect(rl_summary((new CompoundLimiter($used, $fresh))->attempt()))->toBe([0, T0 + 30, false]);
	});

	it('keeps the later retry time when accepting limiters have equal remaining tokens', function () {
		$a = new WindowLimiter('a', 3, 90, Policy::FixedWindow, $this->storage, $this->clock);
		$b = new WindowLimiter('b', 3, 30, Policy::FixedWindow, $this->storage, $this->clock);

		expect(rl_summary((new CompoundLimiter($a, $b))->attempt(3)))->toBe([0, T0 + 90, true]);
	});

	it('ranks a later retry time above fewer remaining tokens among refusals', function () {
		$bucket = new TokenBucketLimiter('slow', 5, new Refill(60, 1), $this->storage, $this->clock);
		$window = new WindowLimiter('quick', 3, 30, Policy::FixedWindow, $this->storage, $this->clock);
		$bucket->attempt(3);
		$window->attempt(3);

		expect(rl_summary((new CompoundLimiter($window, $bucket))->attempt(3)))->toBe([2, T0 + 60, false])
			->and(rl_summary((new CompoundLimiter($bucket, $window))->attempt(3)))->toBe([2, T0 + 60, false]);
	});

	it('reports the fewest remaining tokens among allowances even when each limiter reads a later time', function () {
		$ticking = new class () implements \Cacti\RateLimiter\Clock {
			private float $time = T0;

			public function now() : float {
				return $this->time += 0.001;
			}

			public function sleep(float $seconds) : void {
			}
		};
		$tight = new WindowLimiter('tight', 3, 600, Policy::SlidingWindow, $this->storage, $ticking);
		$loose = new WindowLimiter('loose', 200, 600, Policy::SlidingWindow, $this->storage, $ticking);

		expect((new CompoundLimiter($tight, $loose))->attempt()->remaining())->toBe(2)
			->and((new CompoundLimiter($loose, $tight))->attempt()->remaining())->toBe(1);
	});

	it('ranks any refusal above any allowance, whatever the clock reads', function () {
		$clock = new ManualClock(-1_000.0);
		$used  = new WindowLimiter('early', 1, 30, Policy::FixedWindow, $this->storage, $clock);
		$fresh = new WindowLimiter('late', 5, 30, Policy::FixedWindow, $this->storage, $clock);
		$used->attempt();

		expect((new CompoundLimiter($fresh, $used))->attempt()->allowed())->toBeFalse()
			->and((new CompoundLimiter($used, $fresh))->attempt()->allowed())->toBeFalse();
	});

	it('ranks fewer remaining tokens higher between refusals with the same retry time', function () {
		$bucket = new TokenBucketLimiter('bucket', 5, new Refill(60, 1), $this->storage, $this->clock);
		$window = new WindowLimiter('window', 3, 60, Policy::FixedWindow, $this->storage, $this->clock);
		$bucket->attempt(4);
		$window->attempt(3);

		expect(rl_summary((new CompoundLimiter($bucket, $window))->attempt(2)))->toBe([0, T0 + 60, false]);
	});

	it('reports the first of equally restrictive outcomes', function () {
		$one = new WindowLimiter('one', 1, 30, Policy::FixedWindow, $this->storage, $this->clock);
		$two = new WindowLimiter('two', 2, 30, Policy::FixedWindow, $this->storage, $this->clock);
		$one->attempt();
		$two->attempt(2);

		expect((new CompoundLimiter($one, $two))->attempt()->capacity())->toBe(1);
	});

	it('clears every limiter and cannot book', function () {
		$limiter = new CompoundLimiter($this->wide, $this->narrow);
		$limiter->attempt(2);
		$limiter->clear();

		expect($this->narrow->attempt(0)->remaining())->toBe(2)
			->and($this->wide->attempt(0)->remaining())->toBe(5)
			->and(fn () => $limiter->book())->toThrow(BookingNotSupportedException::class, 'Cacti\RateLimiter\CompoundLimiter only answers attempts made now; it cannot book tokens for later.');
	});

	it('gives tokens back to every limiter', function () {
		$limiter = new CompoundLimiter($this->wide, $this->narrow);
		$limiter->attempt(2);
		$limiter->refund();

		expect($this->narrow->attempt(0)->remaining())->toBe(1)
			->and($this->wide->attempt(0)->remaining())->toBe(4);
	});

	it('needs at least one limiter', function () {
		expect(fn () => new CompoundLimiter())->toThrow(InvalidConfigurationException::class, 'A compound limiter needs at least one limiter.');
	});
});

describe('LimiterFactory', function () {
	it('builds one limiter per key for each policy', function (array $config, string $class) {
		$factory = LimiterFactory::fromArray($config, new InMemoryStorage(), new ManualClock(T0));

		expect($factory->forKey('alice'))->toBeInstanceOf($class)
			->and($factory->config->name)->toBe($config['name']);
	})->with([
		'fixed'   => [['name' => 'f', 'policy' => 'fixed_window', 'max' => 2, 'window' => 60], WindowLimiter::class],
		'sliding' => [['name' => 's', 'policy' => 'sliding_window', 'max' => 2, 'window' => 60], WindowLimiter::class],
		'bucket'  => [['name' => 'b', 'policy' => 'token_bucket', 'max' => 2, 'refill' => ['every' => 60]], TokenBucketLimiter::class],
		'none'    => [['name' => 'n', 'policy' => 'no_limit'], NoLimiter::class],
	]);

	it('keeps separate state per key under the configured name', function () {
		$storage = new InMemoryStorage();
		$factory = new LimiterFactory(new LimiterConfig('login', Policy::FixedWindow, 1, 60), $storage, new ManualClock(T0));

		expect($factory->forKey('alice')->attempt()->allowed())->toBeTrue()
			->and($factory->forKey('alice')->attempt()->allowed())->toBeFalse()
			->and($factory->forKey('bob')->attempt()->allowed())->toBeTrue()
			->and($storage->fetch('login:alice'))->not->toBeNull()
			->and($factory->forKey()->attempt()->allowed())->toBeTrue()
			->and($storage->fetch('login:'))->not->toBeNull();
	});

	it('honours the sliding and token bucket settings it was given', function () {
		$storage = new InMemoryStorage();
		$clock   = new ManualClock(T0);
		$sliding = new LimiterFactory(new LimiterConfig('s', Policy::SlidingWindow, 2, 100), $storage, $clock);
		$bucket  = new LimiterFactory(new LimiterConfig('b', Policy::TokenBucket, 3, refill: new Refill(10, 1)), $storage, $clock);

		$sliding->forKey('x')->attempt(2);
		$bucket->forKey('x')->attempt(3);

		expect(Time::toFloat($sliding->forKey('x')->attempt()->retryAt()))->toBe(T0 + 150)
			->and(Time::toFloat($bucket->forKey('x')->attempt()->retryAt()))->toBe(T0 + 10)
			->and($bucket->forKey('x')->attempt()->capacity())->toBe(3);
	});

	it('uses the system clock by default', function () {
		$factory = LimiterFactory::fromArray(['name' => 'n', 'policy' => 'fixed_window', 'max' => 1, 'window' => 60], new InMemoryStorage());

		expect($factory->forKey('x')->attempt()->allowed())->toBeTrue();
	});
});

it('is implemented by every limiter', function () {
	$storage = new InMemoryStorage();

	foreach ([rl_window(1, 1, false, $storage), new TokenBucketLimiter('b', 1, new Refill(1), $storage), new NoLimiter(), new CompoundLimiter(new NoLimiter())] as $limiter) {
		expect($limiter)->toBeInstanceOf(Limiter::class);
	}

	expect((new NoLimiter())->book())->toBeInstanceOf(Booking::class);
});

it('refuses a longest wait that is not a number', function (Limiter $limiter) {
	$limiter->attempt(3);

	expect(fn () => $limiter->book(1, NAN))->toThrow(InvalidConfigurationException::class);
})->with([
	'fixed window'   => fn () => rl_window(3, 60, false),
	'sliding window' => fn () => rl_window(3, 60, true),
	'token bucket'   => fn () => new TokenBucketLimiter('k', 3, new Refill(1, 10), new InMemoryStorage(), new ManualClock(T0)),
]);
