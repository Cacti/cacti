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

use Cacti\Clock\DatePoint;
use Cacti\Tests\Helpers\Clock\ClockSensitiveTrait;

require_once dirname(__DIR__, 2) . '/Helpers/Clock/ClockSensitiveTrait.php';

uses(ClockSensitiveTrait::class);

mutates(DatePoint::class);

describe('DatePoint construction', function () {
	it('is the current time of a mocked global clock', function () {
		$this->mockTime(new DateTimeImmutable('2026-07-04 10:20:30.123456', new DateTimeZone('America/Chicago')));

		$point = new DatePoint();

		expect($point)->toBeInstanceOf(DateTimeImmutable::class)
			->and($point->format('Y-m-d H:i:s.u e'))->toBe('2026-07-04 10:20:30.123456 America/Chicago');
	});

	it('reads relative strings from the mocked time, in the clock zone', function () {
		$this->mockTime(new DateTimeImmutable('2026-07-04 10:20:30', new DateTimeZone('America/Chicago')));

		expect((new DatePoint('+1 hour'))->format('Y-m-d H:i:s e'))->toBe('2026-07-04 11:20:30 America/Chicago')
			->and((new DatePoint('tomorrow'))->format('Y-m-d H:i:s'))->toBe('2026-07-05 00:00:00')
			->and((new DatePoint('2026-01-01 08:00'))->format('Y-m-d H:i:s e'))->toBe('2026-01-01 08:00:00 America/Chicago');
	});

	it('takes the zone named in the string, then the zone given, then the clock zone', function () {
		$this->mockTime(new DateTimeImmutable('2026-07-04 10:20:30', new DateTimeZone('UTC')));

		$tokyo = new DateTimeZone('Asia/Tokyo');

		expect((new DatePoint('2026-01-01 08:00 Europe/Paris', $tokyo))->format('Y-m-d H:i e'))->toBe('2026-01-01 08:00 Europe/Paris')
			->and((new DatePoint('2026-01-01 08:00', $tokyo))->format('Y-m-d H:i e'))->toBe('2026-01-01 08:00 Asia/Tokyo')
			->and((new DatePoint('now', $tokyo))->format('Y-m-d H:i:s e'))->toBe('2026-07-04 19:20:30 Asia/Tokyo')
			->and((new DatePoint('+1 day', $tokyo))->format('Y-m-d H:i:s e'))->toBe('2026-07-05 19:20:30 Asia/Tokyo')
			->and((new DatePoint('@0'))->format('Y-m-d H:i:s P'))->toBe('1970-01-01 00:00:00 +00:00');
	});

	it('reads from a reference time instead of the global clock when given one', function () {
		$this->mockTime('2026-07-04 10:20:30');

		$reference = new DateTimeImmutable('2000-02-29 12:00:00.5', new DateTimeZone('UTC'));

		expect((new DatePoint('now', null, $reference))->format('Y-m-d H:i:s.u'))->toBe('2000-02-29 12:00:00.500000')
			->and((new DatePoint('+1 day', null, $reference))->format('Y-m-d H:i:s.u'))->toBe('2000-03-01 12:00:00.500000');
	});

	it('refuses a string PHP cannot read', function () {
		expect(fn () => new DatePoint('not a date at all'))->toThrow(DateMalformedStringException::class);
	});

	it('advances with the mocked clock', function () {
		$clock = $this->mockTime('2026-01-01 00:00:00');

		$before = new DatePoint();
		$clock->sleep(90);
		$after = new DatePoint();

		expect($after->getTimestamp() - $before->getTimestamp())->toBe(90);
	});
});

describe('DatePoint helpers', function () {
	it('creates from a format and returns a DatePoint', function () {
		$point = DatePoint::createFromFormat('Y-m-d H:i', '2026-05-06 07:08', new DateTimeZone('Europe/Paris'));

		expect($point)->toBeInstanceOf(DatePoint::class)
			->and($point->format('Y-m-d H:i e'))->toBe('2026-05-06 07:08 Europe/Paris')
			->and(DatePoint::createFromFormat('Y-m-d', '2026-05-06')->format('Y-m-d'))->toBe('2026-05-06');
	});

	it('throws with the parse errors when the date does not match the format', function (string $datetime, string $message) {
		try {
			DatePoint::createFromFormat('Y-m-d', $datetime);
			$this->fail('A date that does not match the format was accepted.');
		} catch (DateMalformedStringException $error) {
			expect($error->getMessage())->toBe($message);
		}
	})->with([
		'leading junk' => ['x2026', 'Unexpected data found. Not enough data available to satisfy format'],
		'too short'    => ['2026-05', 'Not enough data available to satisfy format'],
	]);

	it('creates from integer and fractional timestamps, in UTC', function (int|float $timestamp, string $expected) {
		$point = DatePoint::createFromTimestamp($timestamp);

		expect($point)->toBeInstanceOf(DatePoint::class)
			->and($point->format('Y-m-d H:i:s.u P'))->toBe($expected);
	})->with([
		'epoch'       => [0, '1970-01-01 00:00:00.000000 +00:00'],
		'integer'     => [1_767_225_600, '2026-01-01 00:00:00.000000 +00:00'],
		'fraction'    => [1_767_225_600.25, '2026-01-01 00:00:00.250000 +00:00'],
		'micro'       => [1.000001, '1970-01-01 00:00:01.000001 +00:00'],
		'rounded'     => [1.0000004, '1970-01-01 00:00:01.000000 +00:00'],
		'negative'    => [-1.5, '1969-12-31 23:59:58.500000 +00:00'],
	]);

	it('modifies to a DatePoint and throws for a modifier PHP cannot read', function () {
		$point = DatePoint::createFromTimestamp(0)->modify('+2 days');

		expect($point)->toBeInstanceOf(DatePoint::class)
			->and($point->format('Y-m-d'))->toBe('1970-01-03')
			->and(fn () => $point->modify('nonsense words'))->toThrow(DateMalformedStringException::class);
	});

	it('gets and sets the microsecond without changing the second', function () {
		$point = DatePoint::createFromTimestamp(1_767_225_600.123456);
		$set   = $point->setMicrosecond(999_999);

		expect($point->getMicrosecond())->toBe(123456)
			->and($set)->toBeInstanceOf(DatePoint::class)
			->and($set->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 00:00:00.999999')
			->and($set->setMicrosecond(0)->format('Y-m-d H:i:s.u'))->toBe('2026-01-01 00:00:00.000000')
			->and($point->format('u'))->toBe('123456');
	});

	it('sets the microsecond safely across a daylight-saving change', function () {
		// 01:30 happens twice in New York on this day; this is the second one.
		$point = DatePoint::createFromTimestamp(1_793_514_600.5)->setTimezone(new DateTimeZone('America/New_York'));

		expect($point->format('H:i:s T'))->toBe('01:30:00 EST')
			->and($point->setMicrosecond(1)->getTimestamp())->toBe(1_793_514_600);
	});

	it('refuses a microsecond outside 0 to 999999', function (int $microsecond) {
		expect(fn () => DatePoint::createFromTimestamp(0)->setMicrosecond($microsecond))
			->toThrow(DateRangeError::class, sprintf('DatePoint::setMicrosecond(): Argument #1 ($microsecond) must be between 0 and 999999, %d given', $microsecond));
	})->with([
		'negative' => [-1],
		'too big'  => [1_000_000],
	]);
});
