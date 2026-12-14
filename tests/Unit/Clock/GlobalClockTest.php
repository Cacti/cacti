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
use Cacti\Clock\ClockAwareTrait;
use Cacti\Clock\ClockInterface;
use Cacti\Clock\DatePoint;
use Cacti\Clock\MockClock;
use Cacti\Clock\SystemClock;
use Cacti\Tests\Helpers\Clock\ClockSensitiveTrait;
use Psr\Clock\ClockInterface as PsrClockInterface;
use function Cacti\Clock\now;

require_once dirname(__DIR__, 2) . '/Helpers/Clock/ClockSensitiveTrait.php';

uses(ClockSensitiveTrait::class);

mutates(Clock::class, ClockAwareTrait::class);

/**
 * A PSR-20 clock with no sleep(), standing at a fixed time.
 *
 * @param string $time The time it reports, read in UTC.
 *
 * @return PsrClockInterface
 */
function clock_test_psr_clock(string $time) : PsrClockInterface {
	return new class ($time) implements PsrClockInterface {
		public function __construct(private readonly string $time) {
		}

		public function now() : DateTimeImmutable {
			return new DateTimeImmutable($this->time, new DateTimeZone('UTC'));
		}
	};
}

/**
 * An object that uses ClockAwareTrait and exposes its now() as time().
 *
 * @return object
 */
function clock_test_aware() : object {
	return new class () {
		use ClockAwareTrait;

		/**
		 * @return DatePoint The time of the object's clock.
		 */
		public function time() : DatePoint {
			return $this->now();
		}
	};
}

describe('the global clock', function () {
	it('is a SystemClock until it is replaced', function () {
		$property = new ReflectionProperty(Clock::class, 'globalClock');
		$saved    = $property->getValue();

		try {
			$property->setValue(null, null);

			$clock = Clock::get();

			expect($clock)->toBeInstanceOf(SystemClock::class)
				->and(Clock::get())->toBe($clock);
		} finally {
			$property->setValue(null, $saved);
		}
	});

	it('is replaced by a Cacti clock as it is', function () {
		$mock = new MockClock('2026-02-03 04:05:06');

		Clock::set($mock);

		expect(Clock::get())->toBe($mock);
	});

	it('wraps a PSR-20 clock so that it can still pause', function () {
		Clock::set(clock_test_psr_clock('2026-02-03 04:05:06'));

		$global = Clock::get();
		$start  = hrtime(true);

		$global->sleep(0.02);

		expect($global)->toBeInstanceOf(Clock::class)
			->and($global->now()->format('Y-m-d H:i:s'))->toBe('2026-02-03 04:05:06')
			->and((hrtime(true) - $start) / 1e9)->toBeGreaterThanOrEqual(0.019);
	});

	it('refuses a Clock that would read itself', function () {
		$before = Clock::get();

		expect(fn () => Clock::set(new Clock()))
			->toThrow(InvalidArgumentException::class, 'A Clock that reads the global clock cannot become the global clock.')
			->and(Clock::get())->toBe($before);

		expect(fn () => Clock::set(new Clock(new Clock())))
			->toThrow(InvalidArgumentException::class, 'A Clock that reads the global clock cannot become the global clock.')
			->and(fn () => Clock::set(new Clock(new Clock(new Clock()))))->toThrow(InvalidArgumentException::class)
			->and(Clock::get())->toBe($before);

		Clock::set(new Clock(new Clock(new MockClock('2026-01-01'))));

		expect(Clock::get()->now()->format('Y-m-d'))->toBe('2026-01-01');

		Clock::set(new Clock(new MockClock('2026-01-01')));

		expect(Clock::get()->now()->format('Y-m-d'))->toBe('2026-01-01');
	});
});

describe('a Clock instance', function () {
	it('reads the global clock at each call when given no clock', function () {
		$clock = new Clock();
		$mock  = $this->mockTime('2026-02-03 04:05:06');

		expect($clock->now())->toBeInstanceOf(DatePoint::class)
			->and($clock->now()->format('Y-m-d H:i:s'))->toBe('2026-02-03 04:05:06');

		$clock->sleep(60);

		expect($mock->now()->format('H:i:s'))->toBe('04:06:06');

		Clock::set(new MockClock('2030-01-01'));

		expect($clock->now()->format('Y-m-d'))->toBe('2030-01-01');
	});

	it('returns the time of the clock it wraps as a DatePoint, keeping a DatePoint as is', function () {
		$point = new DatePoint('2026-02-03 04:05:06', new DateTimeZone('UTC'), new DateTimeImmutable());
		$mock  = new MockClock($point);
		$psr   = new Clock(clock_test_psr_clock('2026-02-03 04:05:06'));

		expect((new Clock($mock))->now())->toBe($point)
			->and($psr->now())->toBeInstanceOf(DatePoint::class)
			->and($psr->now()->format('Y-m-d H:i:s e'))->toBe('2026-02-03 04:05:06 UTC');
	});

	it('pauses through a Cacti clock it wraps, and in real time for a PSR-20 clock', function () {
		$mock  = new MockClock('2026-01-01 00:00:00');
		$start = hrtime(true);

		(new Clock($mock))->sleep(3600);

		expect($mock->now()->format('H:i'))->toBe('01:00')
			->and((hrtime(true) - $start) / 1e9)->toBeLessThan(0.5);

		$start = hrtime(true);

		(new Clock(clock_test_psr_clock('2026-01-01')))->sleep(0.02);

		expect((hrtime(true) - $start) / 1e9)->toBeGreaterThanOrEqual(0.019);
	});

	it('reports in a fixed zone, given or set in a copy', function () {
		$mock   = new MockClock('2026-01-01 12:00:00');
		$clock  = new Clock($mock);
		$paris  = new Clock($mock, new DateTimeZone('Europe/Paris'));
		$tokyo  = $clock->withTimeZone('Asia/Tokyo');

		expect($clock->now()->format('H:i e'))->toBe('12:00 UTC')
			->and($paris->now()->format('H:i e'))->toBe('13:00 Europe/Paris')
			->and($tokyo)->not->toBe($clock)
			->and($tokyo->now()->format('H:i e'))->toBe('21:00 Asia/Tokyo')
			->and($tokyo->now())->toBeInstanceOf(DatePoint::class)
			->and(fn () => $clock->withTimeZone('Nowhere/Land'))->toThrow(InvalidArgumentException::class);
	});
});

describe('now()', function () {
	it('is the current time of the global clock as a DatePoint', function () {
		$this->mockTime('2026-08-09 10:11:12.5');

		expect(now())->toBeInstanceOf(DatePoint::class)
			->and(now()->format('Y-m-d H:i:s.u'))->toBe('2026-08-09 10:11:12.500000')
			->and(now('now')->format('Y-m-d H:i:s'))->toBe('2026-08-09 10:11:12');
	});

	it('reads a modifier relative to the global clock', function () {
		$this->mockTime('2026-08-09 10:11:12');

		expect(now('+1 hour')->format('Y-m-d H:i:s'))->toBe('2026-08-09 11:11:12')
			->and(now('-2 days')->format('Y-m-d'))->toBe('2026-08-07');
	});

	it('wraps a global clock that does not return a DatePoint', function () {
		Clock::set(new MockClock(new DateTimeImmutable('2026-08-09 10:11:12', new DateTimeZone('UTC'))));

		expect(Clock::get()->now())->not->toBeInstanceOf(DatePoint::class)
			->and(now())->toBeInstanceOf(DatePoint::class)
			->and(now()->format('Y-m-d H:i:s'))->toBe('2026-08-09 10:11:12');
	});
});

describe('ClockAwareTrait', function () {
	it('reads the global clock until a clock is set', function () {
		$aware = clock_test_aware();

		$this->mockTime('2026-09-10 11:12:13');

		expect($aware->time())->toBeInstanceOf(DatePoint::class)
			->and($aware->time()->format('Y-m-d H:i:s'))->toBe('2026-09-10 11:12:13');

		Clock::set(new MockClock('2031-01-01'));

		expect($aware->time()->format('Y-m-d'))->toBe('2031-01-01');
	});

	it('reads the clock it is given, as a DatePoint', function () {
		$aware = clock_test_aware();
		$mock  = new MockClock(new DateTimeImmutable('2026-09-10 11:12:13', new DateTimeZone('UTC')));
		$point = new DatePoint('2027-01-01', null, new DateTimeImmutable());

		$this->mockTime('2040-01-01');
		$aware->setClock($mock);

		expect($aware->time())->toBeInstanceOf(DatePoint::class)
			->and($aware->time()->format('Y-m-d H:i:s'))->toBe('2026-09-10 11:12:13');

		$aware->setClock(new MockClock($point));

		expect($aware->time())->toBe($point);

		$aware->setClock(clock_test_psr_clock('2028-02-02'));

		expect($aware->time()->format('Y-m-d'))->toBe('2028-02-02');
	});
});

describe('ClockSensitiveTrait', function () {
	it('freezes the current time by default', function () {
		$before = microtime(true);
		$clock  = $this->mockTime();

		expect($clock)->toBeInstanceOf(MockClock::class)
			->and(Clock::get())->toBe($clock)
			->and((float) $clock->now()->format('U.u'))->toBeGreaterThanOrEqual(floor($before));

		$frozen = $clock->now();
		usleep(2000);

		expect($clock->now())->toEqual($frozen);
	});

	it('mocks from a date, a string read from the current mocked time, and back to the original', function () {
		$original = Clock::get();

		$this->mockTime(new DateTimeImmutable('2026-01-01 00:00:00', new DateTimeZone('UTC')));

		expect(Clock::get()->now()->format('Y-m-d H:i'))->toBe('2026-01-01 00:00');

		$this->mockTime('+1 day');

		expect(Clock::get()->now()->format('Y-m-d H:i'))->toBe('2026-01-02 00:00');

		$restored = $this->mockTime(false);

		expect($restored)->toBe($original)
			->and(Clock::get())->toBe($original);
	});

	it('restores the global clock after each test', function () {
		$original = new MockClock('2001-01-01');
		$test     = new class () {
			use ClockSensitiveTrait {
				saveClockBeforeTest as public;
				restoreClockAfterTest as public;
			}
		};

		Clock::set($original);

		$test->saveClockBeforeTest();
		$test::mockTime('2099-12-31');

		expect(Clock::get()->now()->format('Y'))->toBe('2099');

		$test->restoreClockAfterTest();

		expect(Clock::get())->toBe($original);

		// A second restore without a save leaves the clock alone.
		Clock::set(new MockClock('2050-01-01'));
		$test->restoreClockAfterTest();

		expect(Clock::get()->now()->format('Y'))->toBe('2050')
			->and($test::mockTime(false)->now()->format('Y'))->toBe('2050');
	});

	it('runs its save and restore hooks around every Pest test', function () {
		$hooks = array_map(
			static fn (ReflectionMethod $method) : array => array_map(static fn (ReflectionAttribute $attribute) : string => $attribute->getName(), $method->getAttributes()),
			[new ReflectionMethod($this, 'saveClockBeforeTest'), new ReflectionMethod($this, 'restoreClockAfterTest')],
		);

		expect($hooks)->toBe([[PHPUnit\Framework\Attributes\Before::class], [PHPUnit\Framework\Attributes\After::class]]);

		$this->mockTime('1999-12-31 23:59:59');
	});

	it('finds the clock restored after the previous test mocked it', function () {
		expect(Clock::get()->now()->format('Y'))->not->toBe('1999');
	});
});
