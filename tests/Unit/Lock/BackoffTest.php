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
use Cacti\Lock\Exception\LockMisuse;

mutates(Backoff::class);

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
	'no first pause'   => [[0], 'The first pause must be at least 1 ms.'],
	'shrinking pauses' => [[50, 0.9], 'Pauses must not shrink.'],
	'cap below first'  => [[50, 2.0, 49], 'The longest pause must not be shorter than the first.'],
]);
