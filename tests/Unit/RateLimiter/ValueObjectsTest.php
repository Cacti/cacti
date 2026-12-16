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

use Cacti\Clock\Clock;
use Cacti\Clock\ClockInterface;
use Cacti\RateLimiter\Booking;
use Cacti\RateLimiter\Decision;
use Cacti\RateLimiter\Exception\BookingNotSupportedException;
use Cacti\RateLimiter\Exception\InvalidConfigurationException;
use Cacti\RateLimiter\Exception\LimiterException;
use Cacti\RateLimiter\Exception\LimitExceededException;
use Cacti\RateLimiter\Exception\StorageException;
use Cacti\RateLimiter\Exception\TokenCountException;
use Cacti\RateLimiter\Exception\WaitTooLongException;
use Cacti\RateLimiter\Interval;
use Cacti\RateLimiter\LimiterConfig;
use Cacti\RateLimiter\Policy;
use Cacti\RateLimiter\Refill;
use Cacti\RateLimiter\SystemClock;
use Cacti\RateLimiter\Time;
use Cacti\Tests\Helpers\Clock\ClockSensitiveTrait;
use Cacti\Tests\Helpers\RateLimiter\ManualClock;

require_once dirname(__DIR__, 2) . '/Helpers/RateLimiter/ManualClock.php';
require_once dirname(__DIR__, 2) . '/Helpers/Clock/ClockSensitiveTrait.php';

uses(ClockSensitiveTrait::class);

mutates(Interval::class, Refill::class, LimiterConfig::class, Decision::class, Booking::class, SystemClock::class, Time::class, Policy::class);

describe('Policy', function () {
	it('names every policy with its configuration value', function () {
		expect(array_map(static fn (Policy $policy) : string => $policy->value, Policy::cases()))
			->toBe(['fixed_window', 'sliding_window', 'token_bucket', 'no_limit'])
			->and(Policy::from('sliding_window'))->toBe(Policy::SlidingWindow);
	});

	it('knows which policies count hits in windows', function () {
		expect(Policy::FixedWindow->usesWindows())->toBeTrue()
			->and(Policy::SlidingWindow->usesWindows())->toBeTrue()
			->and(Policy::TokenBucket->usesWindows())->toBeFalse()
			->and(Policy::NoLimit->usesWindows())->toBeFalse();
	});
});

describe('Interval', function () {
	it('reads whole seconds, unit phrases and fixed-length ISO 8601 durations', function (int|string|DateInterval $interval, int $seconds) {
		expect(Interval::toSeconds($interval))->toBe($seconds);
	})->with([
		'integer'            => [60, 60],
		'one second'         => ['1 second', 1],
		'seconds'            => ['30 seconds', 30],
		'minute'             => ['1 minute', 60],
		'minutes padded'     => ['  15   Minutes ', 900],
		'hours'              => ['2 hours', 7200],
		'day'                => ['1 day', 86400],
		'weeks'              => ['2 weeks', 1209600],
		'iso hour'           => ['PT1H', 3600],
		'iso mixed'          => ['P1DT1H1M1S', 90061],
		'iso weeks'          => ['P2W', 1209600],
		'date interval'      => [new DateInterval('PT90S'), 90],
		'longest integer'    => [Interval::MAX_SECONDS, Interval::MAX_SECONDS],
		'longest phrase'     => ['3650 days', Interval::MAX_SECONDS],
		'longest in weeks'   => ['521 weeks', 315_100_800],
		'longest iso'        => ['P3650D', Interval::MAX_SECONDS],
		'shortest iso'       => ['PT1S', 1],
	]);

	it('rejects intervals that are empty, negative, too long, unparseable or of variable length', function (int|string|DateInterval $interval) {
		expect(fn () => Interval::toSeconds($interval))->toThrow(InvalidConfigurationException::class);
	})->with([
		'zero'            => [0],
		'negative'        => [-5],
		'zero phrase'     => ['0 minutes'],
		'unknown unit'    => ['3 fortnights'],
		'words'           => ['soon'],
		'bad iso'         => ['PXYZ'],
		'month'           => ['P1M'],
		'year'            => ['P1Y'],
		'zero iso'        => ['PT0S'],
		'too long'        => [Interval::MAX_SECONDS + 1],
		'phrase too long' => ['3651 days'],
		'weeks too long'  => ['522 weeks'],
		'huge count'      => ['99999999999999999999999 seconds'],
		'iso too long'    => ['P3651D'],
		'iso huge'        => ['P999999999999999999D'],
		'inverted'        => [(static function () : DateInterval {
			$interval         = new DateInterval('PT5S');
			$interval->invert = 1;

			return $interval;
		})()],
	]);

	it('explains which interval it could not use', function () {
		expect(fn () => Interval::toSeconds('soon'))->toThrow(InvalidConfigurationException::class, 'Cannot read "soon" as a length of time.')
			->and(fn () => Interval::toSeconds('P1M'))->toThrow(InvalidConfigurationException::class, 'Months and years vary in length; give the time in days or weeks.')
			->and(fn () => Interval::toSeconds(-1))->toThrow(InvalidConfigurationException::class, 'A limiter window must last between 1 and 315360000 seconds, not -1.')
			->and(fn () => Interval::toSeconds('9999 days'))->toThrow(InvalidConfigurationException::class, 'A limiter window must last between 1 and 315360000 seconds, not "9999 days".')
			->and(fn () => Interval::toSeconds('P3651D'))->toThrow(InvalidConfigurationException::class, 'A limiter window must last between 1 and 315360000 seconds, not "P3651D".');
	});
});

describe('Time', function () {
	it('converts fractional Unix timestamps to dates and back', function () {
		$date = Time::toDateTime(1_000_000.25);

		expect($date->format('U.u'))->toBe('1000000.250000')
			->and(Time::toFloat($date))->toBe(1_000_000.25)
			->and($date->getTimezone()->getName())->toBe('+00:00');
	});

	it('keeps whole-second timestamps exact', function () {
		expect(Time::toDateTime(42.0)->format('U.u'))->toBe('42.000000');
	});
});

describe('Refill', function () {
	it('adds a fixed number of tokens after every whole period', function () {
		$refill = new Refill(60, 5);

		expect($refill->everySeconds)->toBe(60)
			->and($refill->tokens)->toBe(5)
			->and($refill->cyclesIn(59.9))->toBe(0)
			->and($refill->cyclesIn(60.0))->toBe(1)
			->and($refill->cyclesIn(185.0))->toBe(3)
			->and($refill->cyclesIn(-10.0))->toBe(0)
			->and($refill->tokensIn(185.0))->toBe(15)
			->and($refill->secondsUntil(0))->toBe(0)
			->and($refill->secondsUntil(1))->toBe(60)
			->and($refill->secondsUntil(4))->toBe(60)
			->and($refill->secondsUntil(5))->toBe(60)
			->and($refill->secondsUntil(6))->toBe(120)
			->and($refill->secondsUntil(10))->toBe(120)
			->and($refill->secondsUntil(11))->toBe(180)
			->and($refill->secondsUntil(-3))->toBe(0)
			->and((new Refill(60, 1))->secondsUntil(-3))->toBe(0)
			->and((new Refill(7, 1))->secondsUntil(3))->toBe(21);
	});

	it('is built from any interval form', function () {
		expect(Refill::every('10 minutes', 7))->toEqual(new Refill(600, 7))
			->and(Refill::every(30))->toEqual(new Refill(30, 1));
	});

	it('rejects a refill that never adds tokens', function () {
		expect(fn () => new Refill(60, 0))->toThrow(InvalidConfigurationException::class, 'Each refill must add at least one token, not 0.')
			->and(fn () => new Refill(0, 1))->toThrow(InvalidConfigurationException::class);
	});
});

describe('LimiterConfig', function () {
	it('reads a sliding window configuration', function () {
		$config = LimiterConfig::fromArray(['name' => 'login', 'policy' => 'sliding_window', 'max' => 5, 'window' => '10 minutes']);

		expect($config)->toEqual(new LimiterConfig('login', Policy::SlidingWindow, 5, 600));
	});

	it('reads a token bucket configuration with its refill', function () {
		$config = LimiterConfig::fromArray(['name' => 'api', 'policy' => Policy::TokenBucket, 'max' => 10, 'refill' => ['every' => '1 minute', 'tokens' => 2]]);

		expect($config->refill)->toEqual(new Refill(60, 2))
			->and($config->max)->toBe(10)
			->and(LimiterConfig::fromArray(['name' => 'api', 'policy' => 'token_bucket', 'max' => 3, 'refill' => ['every' => 5]])->refill)->toEqual(new Refill(5, 1));
	});

	it('needs nothing but a name for an unlimited policy', function () {
		expect(LimiterConfig::fromArray(['name' => 'open', 'policy' => 'no_limit']))->toEqual(new LimiterConfig('open', Policy::NoLimit));
	});

	it('rejects incomplete or contradictory configurations', function (array $config, string $message) {
		expect(fn () => LimiterConfig::fromArray($config))->toThrow(InvalidConfigurationException::class, $message);
	})->with([
		'no name'            => [['policy' => 'no_limit'], 'Every limiter needs a "name".'],
		'empty name'         => [['name' => '', 'policy' => 'no_limit'], 'Every limiter needs a "name".'],
		'numeric name'       => [['name' => 5, 'policy' => 'no_limit'], 'Every limiter needs a "name".'],
		'no policy'          => [['name' => 'x'], 'The "x" limiter has policy "", but only fixed_window, sliding_window, token_bucket and no_limit exist.'],
		'unknown policy'     => [['name' => 'x', 'policy' => 'leaky'], 'The "x" limiter has policy "leaky", but only fixed_window, sliding_window, token_bucket and no_limit exist.'],
		'zero max'           => [['name' => 'x', 'policy' => 'fixed_window', 'max' => 0, 'window' => 60], 'The "x" limiter must allow at least one token, not 0.'],
		'text max'           => [['name' => 'x', 'policy' => 'fixed_window', 'max' => '5', 'window' => 60], 'The "max" of the "x" limiter must be a whole number.'],
		'no window'          => [['name' => 'x', 'policy' => 'fixed_window', 'max' => 1], 'The "x" limiter needs a "window".'],
		'no refill'          => [['name' => 'x', 'policy' => 'token_bucket', 'max' => 1], 'The "x" token bucket needs a "refill" with an "every".'],
		'refill not array'   => [['name' => 'x', 'policy' => 'token_bucket', 'max' => 1, 'refill' => '1 minute'], 'The "x" token bucket needs a "refill" with an "every".'],
		'refill no every'    => [['name' => 'x', 'policy' => 'token_bucket', 'max' => 1, 'refill' => ['tokens' => 2]], 'The "x" token bucket needs a "refill" with an "every".'],
		'text tokens'        => [['name' => 'x', 'policy' => 'token_bucket', 'max' => 1, 'refill' => ['every' => 5, 'tokens' => 'two']], 'The refill "tokens" of the "x" limiter must be a whole number.'],
	]);

	it('validates direct construction too', function () {
		expect(fn () => new LimiterConfig('x', Policy::SlidingWindow, 1, 0))->toThrow(InvalidConfigurationException::class, 'The "x" limiter needs a window of at least one second, not 0.')
			->and(fn () => new LimiterConfig('x', Policy::TokenBucket, 0, refill: new Refill(1)))->toThrow(InvalidConfigurationException::class, 'The "x" limiter must allow at least one token, not 0.')
			->and(fn () => new LimiterConfig('', Policy::NoLimit))->toThrow(InvalidConfigurationException::class, 'Every limiter needs a "name".')
			->and(fn () => new LimiterConfig('x', Policy::TokenBucket, 3))->toThrow(InvalidConfigurationException::class, 'The "x" token bucket needs a "refill" with an "every".')
			->and((new LimiterConfig('x', Policy::NoLimit, 0, 0))->policy)->toBe(Policy::NoLimit)
			->and((new LimiterConfig('x', Policy::FixedWindow, 1, 1))->windowSeconds)->toBe(1);
	});
});

describe('Decision', function () {
	it('describes an allowed attempt and passes orFail()', function () {
		$decision = new Decision(true, 3, Time::toDateTime(1_000_000.0), 10);

		expect($decision->allowed())->toBeTrue()
			->and($decision->remaining())->toBe(3)
			->and($decision->capacity())->toBe(10)
			->and($decision->retryAt())->toEqual(Time::toDateTime(1_000_000.0))
			->and($decision->orFail())->toBe($decision);
	});

	it('describes an unlimited allowance with no counts at all', function () {
		$decision = Decision::unlimited(Time::toDateTime(5.0));

		expect($decision->allowed())->toBeTrue()
			->and($decision->remaining())->toBeNull()
			->and($decision->capacity())->toBeNull()
			->and(Time::toFloat($decision->retryAt()))->toBe(5.0);
	});

	it('throws a typed exception carrying the decision when a refusal must not pass', function () {
		$decision = new Decision(false, 0, Time::toDateTime(1_000_005.0), 10);

		try {
			$decision->orFail();
			$this->fail('A refusal must throw.');
		} catch (LimitExceededException $e) {
			expect($e)->toBeInstanceOf(LimiterException::class)
				->and($e->getMessage())->toBe('Too many attempts; try again at 1970-01-12T13:46:45+00:00.')
				->and($e->decision())->toBe($decision)
				->and($e->retryAt())->toBe($decision->retryAt())
				->and($e->remaining())->toBe(0)
				->and($e->capacity())->toBe(10);
		}
	});

	it('counts whole seconds until a retry for a Retry-After header', function () {
		$clock    = new ManualClock(1_000_000.0);
		$decision = new Decision(false, 0, Time::toDateTime(1_000_005.0), 1);

		expect($decision->retryAfterSeconds($clock))->toBe(5);
		$clock->advance(4.2);
		expect($decision->retryAfterSeconds($clock))->toBe(1);
		$clock->advance(0.5);
		expect($decision->retryAfterSeconds($clock))->toBe(1);
		$clock->advance(4.5);
		expect($decision->retryAfterSeconds($clock))->toBe(0);
	});

	it('waits until the retry time, and not at all once it has passed', function () {
		$clock    = new ManualClock(1_000_000.0);
		$decision = new Decision(false, 0, Time::toDateTime(1_000_002.5), 1);

		$decision->waitForRetry($clock);
		$decision->waitForRetry($clock);

		expect($clock->sleeps)->toBe([2.5])
			->and($clock->now())->toBe(1_000_002.5);
	});

	it('waits for a fraction of a second too', function () {
		$clock = new ManualClock(1_000_000.0);

		(new Decision(false, 0, Time::toDateTime(1_000_000.5), 1))->waitForRetry($clock);

		expect($clock->sleeps)->toBe([0.5]);
	});

	it('uses the system clock by default', function () {
		$decision = new Decision(true, 1, Time::toDateTime(microtime(true) - 10), 1);

		$decision->waitForRetry();

		expect($decision->retryAfterSeconds())->toBe(0);
	});
});

describe('Booking', function () {
	it('reports when it starts and how long is left to wait', function () {
		$clock    = new ManualClock(1_000_000.0);
		$decision = new Decision(false, 0, Time::toDateTime(1_000_003.0), 2);
		$booking  = new Booking(1_000_003.0, $decision, $clock);

		expect($booking->startsAt())->toBe(1_000_003.0)
			->and($booking->decision())->toBe($decision)
			->and($booking->waitSeconds())->toBe(3.0);

		$booking->waitUntilStart();
		$booking->waitUntilStart();

		expect($clock->sleeps)->toBe([3.0])
			->and($booking->waitSeconds())->toBe(0.0);

		(new Booking(1_000_003.5, $decision, $clock))->waitUntilStart();

		expect($clock->sleeps)->toBe([3.0, 0.5]);

		$clock->advance(5.0);

		expect($booking->waitSeconds())->toBe(0.0);
	});

	it('uses the system clock by default', function () {
		$booking = new Booking(microtime(true) - 1, new Decision(true, 1, Time::toDateTime(0.0), 1));

		$booking->waitUntilStart();

		expect($booking->waitSeconds())->toBe(0.0);
	});
});

describe('SystemClock', function () {
	it('reads the current time and sleeps for the requested duration', function () {
		$clock  = new SystemClock();
		$before = microtime(true);
		$now    = $clock->now();

		$clock->sleep(0.02);

		expect($now)->toBeGreaterThanOrEqual(floor($before * 1e6) / 1e6)
			->and(microtime(true) - $now)->toBeGreaterThanOrEqual(0.019);
	});

	it('returns at once for a duration that is not positive', function () {
		$clock = new SystemClock();
		$start = microtime(true);

		$clock->sleep(0.0);
		$clock->sleep(-0.5);
		$clock->sleep(-30.0);

		expect(microtime(true) - $start)->toBeLessThan(0.01);
	});

	it('reads and pauses the global clock by default, so mocking the time reaches it', function () {
		$clock = new SystemClock();
		$mock  = $this->mockTime(new DateTimeImmutable('2026-01-01 00:00:00.25', new DateTimeZone('Europe/Paris')));

		expect($clock->now())->toBe(1_767_222_000.25);

		$clock->sleep(90.5);

		expect($mock->now()->format('H:i:s.u'))->toBe('00:01:30.750000')
			->and($clock->now())->toBe(1_767_222_090.75);
	});

	it('reads and pauses the clock it is given, forwarding only positive pauses', function () {
		$given = new class () implements ClockInterface {
			/** @var list<float|int> */
			public array $sleeps = [];

			public function now() : DateTimeImmutable {
				return new DateTimeImmutable('2026-01-01 00:00:00.000001', new DateTimeZone('UTC'));
			}

			public function sleep(float|int $seconds) : void {
				$this->sleeps[] = $seconds;
			}

			public function withTimeZone(DateTimeZone|string $timezone) : static {
				return $this;
			}
		};
		$clock = new SystemClock($given);
		$this->mockTime('2040-01-01');

		$clock->sleep(0.0);
		$clock->sleep(-0.5);
		$clock->sleep(-1.0);
		$clock->sleep(0.25);

		expect($clock->now())->toBe(1_767_225_600.000001)
			->and($given->sleeps)->toBe([0.25])
			->and(Clock::get()->now()->format('Y'))->toBe('2040');
	});
});

describe('Exceptions', function () {
	it('share one interface and keep their payloads', function () {
		$decision = new Decision(false, 0, Time::toDateTime(0.0), 1);
		$wait     = new WaitTooLongException(12.5, 2.0, $decision);

		expect($wait)->toBeInstanceOf(LimiterException::class)
			->and($wait->decision())->toBe($decision)
			->and($wait->getMessage())->toBe('The tokens would only be free in 12.5 seconds; the caller allowed 2.')
			->and(new BookingNotSupportedException('CompoundLimiter'))->toBeInstanceOf(LimiterException::class)
			->and((new BookingNotSupportedException('CompoundLimiter'))->getMessage())->toBe('CompoundLimiter only answers attempts made now; it cannot book tokens for later.')
			->and(new InvalidConfigurationException('x'))->toBeInstanceOf(LimiterException::class)
			->and(new TokenCountException('x'))->toBeInstanceOf(LimiterException::class)
			->and(new StorageException('x'))->toBeInstanceOf(LimiterException::class);
	});
});
