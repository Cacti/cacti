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

use Cacti\Lock\Lease;
use Cacti\Tests\Helpers\Lock\ManualClock;

require_once dirname(__DIR__, 2) . '/Helpers/Lock/Autoload.php';

mutates(Lease::class);

test('a lease without an end never lapses', function () {
	$clock = new ManualClock();
	$lease = Lease::forever();
	$clock->advance(1e9);

	expect($lease->expiresAt)->toBeNull()
		->and($lease->secondsLeft($clock))->toBeNull()
		->and($lease->hasLapsed($clock))->toBeFalse();
});

test('a lease lapses at its end and not before', function () {
	$clock = new ManualClock(100.0);
	$lease = Lease::after(30.0, $clock);

	expect($lease->expiresAt)->toBe(130.0)
		->and($lease->secondsLeft($clock))->toBe(30.0)
		->and(Lease::until(130.0)->expiresAt)->toBe(130.0);

	$clock->advance(29.5);
	expect($lease->hasLapsed($clock))->toBeFalse()
		->and($lease->secondsLeft($clock))->toBe(0.5);

	$clock->advance(0.5);
	expect($lease->hasLapsed($clock))->toBeTrue();
});
