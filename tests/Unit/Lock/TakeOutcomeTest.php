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

use Cacti\Lock\TakeOutcome;

test('outcomes have stable names', function (string $name, TakeOutcome $outcome) {
	expect(TakeOutcome::from($name))->toBe($outcome);
})->with([
	['taken', TakeOutcome::Taken],
	['held-elsewhere', TakeOutcome::HeldElsewhere],
]);
