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

use Cacti\Clock\ClockInterface;
use Cacti\Clock\DatePoint;
use Cacti\Clock\MockClock;
use Cacti\Clock\MonotonicClock;
use Cacti\Clock\SystemClock;
use Cacti\Clock\Time;
use Cacti\Tests\Helpers\Clock\ClockSensitiveTrait;
use Psr\Clock\ClockInterface as PsrClockInterface;

require_once dirname(__DIR__, 2) . '/Helpers/Clock/ClockSensitiveTrait.php';

uses(ClockSensitiveTrait::class);

mutates(SystemClock::class, MonotonicClock::class, MockClock::class, Time::class);

describe('Time', function () {
	it('resolves zones from objects, names and the PHP default', function () {
		$paris   = new DateTimeZone('Europe/Paris');
		$default = date_default_timezone_get();

		try {
			date_default_timezone_set('Asia/Tokyo');

			expect(Time::zone($paris))->toBe($paris)
				->and(Time::zone('America/Chicago')->getName())->toBe('America/Chicago')
				->and(Time::zone('+05:30')->getName())->toBe('+05:30')
				->and(Time::zone(null)->getName())->toBe('Asia/Tokyo');
		} finally {
			date_default_timezone_set($default);
		}
	});

	it('refuses a name that is not a time zone, keeping the reason', function () {
		try {
			Time::zone('Nowhere/Land');
			$this->fail('An unknown zone was accepted.');
		} catch (InvalidArgumentException $error) {
			expect($error->getMessage())->toContain('Nowhere/Land')
				->and($error->getCode())->toBe(0)
				->and($error->getPrevious())->toBeInstanceOf(Exception::class);
		}
	});

	it('round-trips instants through microseconds on both sides of the epoch', function (int $microseconds, string $expected) {
		$date = Time::fromMicroseconds($microseconds, new DateTimeZone('UTC'));

		expect($date->format('Y-m-d H:i:s.u'))->toBe($expected)
			->and(Time::toMicroseconds($date))->toBe($microseconds);
	})->with([
		'epoch'             => [0, '1970-01-01 00:00:00.000000'],
		'just after'        => [1, '1970-01-01 00:00:00.000001'],
		'just before'       => [-1, '1969-12-31 23:59:59.999999'],
		'half before'       => [-1_500_000, '1969-12-31 23:59:58.500000'],
		'whole second'      => [1_000_000, '1970-01-01 00:00:01.000000'],
		'whole before'      => [-2_000_000, '1969-12-31 23:59:58.000000'],
		'modern'            => [1_767_225_600_123_456, '2026-01-01 00:00:00.123456'],
	]);

	it('expresses an instant in the requested zone', function () {
		$date = Time::fromMicroseconds(0, new DateTimeZone('America/New_York'));

		expect($date->format('Y-m-d H:i T e'))->toBe('1969-12-31 19:00 EST America/New_York');
	});
});

describe('SystemClock', function () {
	it('is a PSR-20 clock that reads the host time', function () {
		$clock  = new SystemClock('UTC');
		$before = microtime(true);
		$now    = $clock->now();
		$after  = microtime(true);

		expect($clock)->toBeInstanceOf(PsrClockInterface::class)
			->and($clock)->toBeInstanceOf(ClockInterface::class)
			->and((float) $now->format('U.u'))->toBeGreaterThanOrEqual(floor($before * 1e6) / 1e6)
			->and((float) $now->format('U.u'))->toBeLessThanOrEqual($after + 0.000001);
	});

	it('reports in its zone, which defaults to the PHP zone', function () {
		$default = date_default_timezone_get();

		try {
			date_default_timezone_set('Australia/Sydney');

			expect((new SystemClock())->now()->getTimezone()->getName())->toBe('Australia/Sydney')
				->and((new SystemClock('Europe/Berlin'))->now()->getTimezone()->getName())->toBe('Europe/Berlin')
				->and((new SystemClock(new DateTimeZone('-03:00')))->now()->getTimezone()->getName())->toBe('-03:00');
		} finally {
			date_default_timezone_set($default);
		}
	});

	it('changes zone in a copy and leaves the original alone', function () {
		$clock = new SystemClock('UTC');
		$paris = $clock->withTimeZone('Europe/Paris');
		$tokyo = $clock->withTimeZone(new DateTimeZone('Asia/Tokyo'));

		expect($paris)->not->toBe($clock)
			->and($paris)->toBeInstanceOf(SystemClock::class)
			->and($paris->now()->getTimezone()->getName())->toBe('Europe/Paris')
			->and($tokyo->now()->getTimezone()->getName())->toBe('Asia/Tokyo')
			->and($clock->now()->getTimezone()->getName())->toBe('UTC');
	});

	it('refuses an unknown zone', function () {
		expect(fn () => new SystemClock('Nowhere/Land'))->toThrow(InvalidArgumentException::class)
			->and(fn () => (new SystemClock('UTC'))->withTimeZone('Nowhere/Land'))->toThrow(InvalidArgumentException::class);
	});

	it('sleeps for the requested duration', function () {
		$clock = new SystemClock('UTC');
		$start = hrtime(true);

		$clock->sleep(0.02);
		$clock->sleep(0);

		expect((hrtime(true) - $start) / 1e9)->toBeGreaterThanOrEqual(0.019);
	});

	it('returns at once for a duration that is not positive', function () {
		$clock = new SystemClock('UTC');
		$start = hrtime(true);

		$clock->sleep(0);
		$clock->sleep(-0.5);
		$clock->sleep(-30);

		expect((hrtime(true) - $start) / 1e9)->toBeLessThan(0.01);
	});
});

describe('MonotonicClock', function () {
	it('starts at the wall-clock time', function () {
		$before = microtime(true);
		$clock  = new MonotonicClock('UTC');
		$now    = (float) $clock->now()->format('U.u');

		expect($clock)->toBeInstanceOf(ClockInterface::class)
			->and($now)->toBeGreaterThanOrEqual($before - 0.001)
			->and($now)->toBeLessThanOrEqual(microtime(true) + 0.001);
	});

	it('never goes backwards and advances with real time', function () {
		$clock    = new MonotonicClock('UTC');
		$previous = Time::toMicroseconds($clock->now());

		for ($i = 0; $i < 1000; $i++) {
			$current = Time::toMicroseconds($clock->now());

			expect($current)->toBeGreaterThanOrEqual($previous);

			$previous = $current;
		}

		$before = $clock->now();
		$clock->sleep(0.02);
		$elapsed = Time::toMicroseconds($clock->now()) - Time::toMicroseconds($before);

		expect($elapsed)->toBeGreaterThanOrEqual(19_000)
			->and($elapsed)->toBeLessThan(1_000_000);
	});

	it('does not follow the wall clock once created', function () {
		// A copy shares the offset taken at creation, so two readings agree
		// however the zone differs.
		$clock = new MonotonicClock('UTC');
		$tokyo = $clock->withTimeZone('Asia/Tokyo');

		$utcNow   = Time::toMicroseconds($clock->now());
		$tokyoNow = Time::toMicroseconds($tokyo->now());

		expect($tokyoNow - $utcNow)->toBeGreaterThanOrEqual(0)
			->and($tokyoNow - $utcNow)->toBeLessThan(100_000);
	});

	it('reports in its zone and changes zone in a copy', function () {
		$default = date_default_timezone_get();

		try {
			date_default_timezone_set('America/Denver');

			$clock = new MonotonicClock();
			$paris = $clock->withTimeZone(new DateTimeZone('Europe/Paris'));

			expect($clock->now()->getTimezone()->getName())->toBe('America/Denver')
				->and($paris)->not->toBe($clock)
				->and($paris->now()->getTimezone()->getName())->toBe('Europe/Paris')
				->and($clock->withTimeZone('UTC')->now()->getTimezone()->getName())->toBe('UTC')
				->and(fn () => new MonotonicClock('Nowhere/Land'))->toThrow(InvalidArgumentException::class);
		} finally {
			date_default_timezone_set($default);
		}
	});

	it('returns at once for a duration that is not positive', function () {
		$clock = new MonotonicClock('UTC');
		$start = hrtime(true);

		$clock->sleep(-5);
		$clock->sleep(0.0);

		expect((hrtime(true) - $start) / 1e9)->toBeLessThan(0.01);
	});
});

describe('MockClock', function () {
	it('starts a date without a time at midnight, on every run', function () {
		expect((new MockClock('2026-01-01'))->now()->format('Y-m-d H:i:s.u e'))->toBe('2026-01-01 00:00:00.000000 UTC')
			->and((new MockClock('2026-01-01', 'Asia/Tokyo'))->now()->format('Y-m-d H:i:s.u e'))->toBe('2026-01-01 00:00:00.000000 Asia/Tokyo');
	});

	it('stands still at the time it was given', function () {
		$clock = new MockClock('2026-03-01 12:00:00.250000');

		expect($clock->now()->format('Y-m-d H:i:s.u e'))->toBe('2026-03-01 12:00:00.250000 UTC')
			->and($clock->now())->toEqual($clock->now())
			->and($clock->now())->toBeInstanceOf(DatePoint::class);
	});

	it('reads a date string in the zone it is given', function () {
		$clock = new MockClock('2026-03-01 12:00:00', 'Europe/Paris');

		expect($clock->now()->format('Y-m-d H:i:s e'))->toBe('2026-03-01 12:00:00 Europe/Paris')
			->and($clock->now()->getTimestamp())->toBe(1772362800);
	});

	it('keeps a given date and its zone, or moves it into the zone it is given', function () {
		$date = new DateTimeImmutable('2026-03-01 12:00:00', new DateTimeZone('America/New_York'));

		expect((new MockClock($date))->now())->toBe($date)
			->and((new MockClock($date, new DateTimeZone('UTC')))->now()->format('H:i e'))->toBe('17:00 UTC')
			->and((new MockClock($date, 'Asia/Tokyo'))->now()->format('Y-m-d H:i'))->toBe('2026-03-02 02:00');
	});

	it('starts from the global clock when given no time', function () {
		$this->mockTime('2030-05-05 05:05:05 UTC');

		expect((new MockClock())->now()->format('Y-m-d H:i:s'))->toBe('2030-05-05 05:05:05');
	});

	it('moves forward without waiting when it sleeps, to the microsecond', function () {
		$clock = new MockClock('2026-01-01 00:00:00');
		$start = hrtime(true);

		$clock->sleep(3600);
		$clock->sleep(1.5);
		$clock->sleep(0.000001);

		expect($clock->now()->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 01:00:01.500001')
			->and((hrtime(true) - $start) / 1e9)->toBeLessThan(0.5);
	});

	it('rounds a sleep to the nearest microsecond', function () {
		$clock = new MockClock('2026-01-01 00:00:00');

		$clock->sleep(0.0000016);

		expect($clock->now()->format('s.u'))->toBe('00.000002');

		$clock->sleep(0.0000014);

		expect($clock->now()->format('s.u'))->toBe('00.000003');
	});

	it('stays put for a sleep that is not positive', function () {
		$clock = new MockClock('2026-01-01 00:00:00');

		$clock->sleep(0);
		$clock->sleep(-10);
		$clock->sleep(-0.5);

		expect($clock->now()->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 00:00:00.000000');
	});

	it('keeps its zone across a sleep', function () {
		$clock = new MockClock('2026-03-29 01:30:00', 'Europe/London');

		$clock->sleep(3600);

		// One real hour later, British Summer Time has begun.
		expect($clock->now()->format('Y-m-d H:i:s T e'))->toBe('2026-03-29 03:30:00 BST Europe/London');
	});

	it('moves by relative and absolute modifiers', function () {
		$clock = new MockClock('2026-01-01 00:00:00');

		$clock->modify('+1 hour');

		expect($clock->now()->format('Y-m-d H:i:s'))->toBe('2026-01-01 01:00:00');

		$clock->modify('-1 day');

		expect($clock->now()->format('Y-m-d H:i:s'))->toBe('2025-12-31 01:00:00');

		$clock->modify('2027-06-15 08:00');

		expect($clock->now()->format('Y-m-d H:i:s'))->toBe('2027-06-15 08:00:00');

		$clock->modify('2027-06-15 10:00 +05:00');

		expect($clock->now()->format('Y-m-d H:i:s P'))->toBe('2027-06-15 10:00:00 +05:00')
			->and($clock->now()->getTimestamp())->toBe(1_813_035_600);
	});

	it('refuses a modifier PHP cannot read and does not move', function () {
		$clock = new MockClock('2026-01-01 00:00:00');

		try {
			$clock->modify('sometime soon');
			$this->fail('An unreadable modifier was accepted.');
		} catch (InvalidArgumentException $error) {
			expect($error->getMessage())->toBe('Invalid modifier: "sometime soon". Could not modify the mock clock.')
				->and($error->getCode())->toBe(0)
				->and($error->getPrevious())->toBeInstanceOf(DateMalformedStringException::class);
		}

		expect($clock->now()->format('Y-m-d H:i:s'))->toBe('2026-01-01 00:00:00');
	});

	it('changes zone in a copy, at the same instant', function () {
		$clock = new MockClock('2026-01-01 12:00:00');
		$tokyo = $clock->withTimeZone('Asia/Tokyo');
		$paris = $clock->withTimeZone(new DateTimeZone('Europe/Paris'));

		$tokyo->sleep(60);

		expect($tokyo)->not->toBe($clock)
			->and($tokyo->now()->format('Y-m-d H:i e'))->toBe('2026-01-01 21:01 Asia/Tokyo')
			->and($paris->now()->format('H:i e'))->toBe('13:00 Europe/Paris')
			->and($clock->now()->format('H:i e'))->toBe('12:00 UTC')
			->and(fn () => $clock->withTimeZone('Nowhere/Land'))->toThrow(InvalidArgumentException::class)
			->and(fn () => new MockClock('now', 'Nowhere/Land'))->toThrow(InvalidArgumentException::class);
	});

	it('refuses a date string PHP cannot read', function () {
		expect(fn () => new MockClock('not a date'))->toThrow(DateMalformedStringException::class);
	});
});
