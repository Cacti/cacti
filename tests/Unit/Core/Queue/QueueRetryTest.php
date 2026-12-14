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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 4) . '/lib/api_queue.php';

it('preserves the existing retry schedule for all allowed delivery attempts', function () {
	$strategy = new CactiQueueRetryStrategy();

	foreach (range(1, 100) as $attempt) {
		expect($strategy->delay($attempt))->toBe(min(3600, 2 ** $attempt));
	}
});

it('supports constant, fractional, capped and immediate retry schedules', function () {
	$constant = new CactiQueueRetryStrategy(delay: 9, multiplier: 1);
	$growing  = new CactiQueueRetryStrategy(delay: 3, multiplier: 1.5, max_delay: 8);

	expect($constant->delay(40))->toBe(9)
		->and($growing->delay(1))->toBe(3)
		->and($growing->delay(2))->toBe(5)
		->and($growing->delay(3))->toBe(7)
		->and($growing->delay(4))->toBe(8)
		->and((new CactiQueueRetryStrategy(delay: 0, multiplier: PHP_FLOAT_MAX))->delay(99))->toBe(0)
		->and((new CactiQueueRetryStrategy(delay: 1, multiplier: 1.25))->delay(2))->toBe(1)
		->and((new CactiQueueRetryStrategy(max_delay: 0))->delay(1))->toBe(0)
		->and((new CactiQueueRetryStrategy(multiplier: PHP_FLOAT_MAX, max_delay: 31536000))->delay(99))->toBe(31536000);
});

it('rejects invalid retry settings', function (array $options, string $reason) {
	expect(fn () => new CactiQueueRetryStrategy(...$options))->toThrow(InvalidArgumentException::class, $reason);
})->with([
	'negative delay'      => [['delay' => -1], 'delays'],
	'negative cap'        => [['max_delay' => -1], 'delays'],
	'over one year'       => [['max_delay' => 31536001], 'delays'],
	'decreasing'          => [['multiplier' => 0.99], 'multiplier'],
	'infinite multiplier' => [['multiplier' => INF], 'multiplier'],
	'negative jitter'     => [['jitter' => -0.01], 'jitter'],
	'excessive jitter'    => [['jitter' => 1.01], 'jitter'],
	'undefined jitter'    => [['jitter' => NAN], 'jitter'],
]);

it('varies the backoff inside inclusive bounds without exceeding the cap', function () {
	$low  = new CactiQueueRetryStrategy(11, 2, 24, 0.25, static fn (int $min, int $max) => $min);
	$high = new CactiQueueRetryStrategy(11, 2, 24, 0.25, static fn (int $min, int $max) => $max);

	expect($low->delay(1))->toBe(9)
		->and($high->delay(1))->toBe(13)
		->and($low->delay(2))->toBe(17)
		->and($high->delay(2))->toBe(24)
		->and($low->delay(3))->toBe(18)
		->and($high->delay(3))->toBe(24)
		->and((new CactiQueueRetryStrategy(jitter: 1))->delay(1))->toBeBetween(0, 4);
});

it('respects explicit retry delays and skips jitter when there is no spread', function () {
	$unexpected = static fn () => throw new LogicException('Unexpected jitter');
	$strategy   = new CactiQueueRetryStrategy(2, 2, 60, 0.1, $unexpected);

	expect($strategy->delay(1))->toBe(2)
		->and($strategy->delay(7, 31))->toBe(31)
		->and($strategy->delay(7, 0))->toBe(0)
		->and($strategy->delay(7, -1))->toBe(0)
		->and($strategy->delay(7, 61))->toBe(60);
});

it('supplies whole seconds to a custom source of jitter', function () {
	$draw = static function ($low, $high) : int {
		expect($low)->toBe(6)->and($high)->toBe(10);

		return 7;
	};

	expect((new CactiQueueRetryStrategy(jitter: 0.25, random: $draw))->delay(3))->toBe(7);
});

it('retains the handler failure message with or without a requested delay', function () {
	$normal = new CactiQueueRecoverableException('try later');
	$custom = new CactiQueueRecoverableException('busy', 21);

	expect($normal->getMessage())->toBe('try later')
		->and($normal->retry_delay)->toBeNull()
		->and($custom->getMessage())->toBe('busy')
		->and($custom->retry_delay)->toBe(21);
});
