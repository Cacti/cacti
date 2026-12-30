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

use Cacti\Lock\Exception\LockMisuse;
use Cacti\Lock\Wait;

mutates(Wait::class);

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
