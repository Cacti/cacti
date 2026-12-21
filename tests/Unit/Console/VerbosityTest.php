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

use Cacti\Console\Verbosity;

mutates(Verbosity::class);

describe('Verbosity', function (): void {
	it('has the values of the POLLER_VERBOSITY constants', function (): void {
		expect([Verbosity::None->value, Verbosity::Low->value, Verbosity::Medium->value, Verbosity::High->value, Verbosity::Debug->value])
			->toBe([POLLER_VERBOSITY_NONE, POLLER_VERBOSITY_LOW, POLLER_VERBOSITY_MEDIUM, POLLER_VERBOSITY_HIGH, POLLER_VERBOSITY_DEBUG]);
	});

	it('steps up one level for each -v, from Low to at most Debug', function (int $count, Verbosity $level): void {
		expect(Verbosity::fromCount($count))->toBe($level);
	})->with([[-1, Verbosity::Low], [0, Verbosity::Low], [1, Verbosity::Medium], [2, Verbosity::High], [3, Verbosity::Debug], [4, Verbosity::Debug]]);

	it('shows a message meant for its own level or a lower one', function (): void {
		expect(Verbosity::Medium->shows(Verbosity::Low))->toBeTrue()
			->and(Verbosity::Medium->shows(Verbosity::Medium))->toBeTrue()
			->and(Verbosity::Medium->shows(Verbosity::High))->toBeFalse()
			->and(Verbosity::None->shows(Verbosity::None))->toBeTrue()
			->and(Verbosity::None->shows(Verbosity::Low))->toBeFalse();
	});
});
