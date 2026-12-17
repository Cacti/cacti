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

/*
 * The Token Lifetime rule that include/auth.php and auth_2fa.php share. Both
 * must reach the same answer for the same session: if only one of them calls a
 * verification expired, they redirect to each other without end.
 */

use Cacti\Auth\SecondFactorPolicy;

covers(SecondFactorPolicy::class);
mutates(SecondFactorPolicy::class);

const SECOND_FACTOR_NOW = 1800000000;

test('a stored Token Lifetime is read in minutes', function (mixed $setting, int $seconds) : void {
	expect(SecondFactorPolicy::lifetime($setting))->toBe($seconds);
})->with([
	'one day, the default'         => ['1440', 86400],
	'one week, the longest choice' => ['10080', 604800],
	'an integer'                   => [60, 3600],
	'the smallest value'           => ['1', 60],
]);

test('a Token Lifetime that is not a positive number falls back to one hour', function (mixed $setting) : void {
	expect(SecondFactorPolicy::lifetime($setting))->toBe(3600);
})->with(['zero' => ['0'], 'empty' => [''], 'missing' => [null], 'unset' => [false], 'negative' => ['-5'], 'text' => ['day']]);

test('a verification ends once it is older than the lifetime', function (int $age, bool $expired) : void {
	expect(SecondFactorPolicy::isExpired(SECOND_FACTOR_NOW - $age, 3600, SECOND_FACTOR_NOW))->toBe($expired);
})->with([
	'just verified'              => [0, false],
	'one second short'           => [3599, false],
	'exactly the lifetime'       => [3600, false],
	'one second over'            => [3601, true],
	'verified a lifetime before' => [7200, true],
]);

test('a time restored from the cookie is compared as a number', function () : void {
	expect(SecondFactorPolicy::isExpired((string) (SECOND_FACTOR_NOW - 3601), 3600, SECOND_FACTOR_NOW))->toBeTrue()
		->and(SecondFactorPolicy::isExpired((string) SECOND_FACTOR_NOW, 3600, SECOND_FACTOR_NOW))->toBeFalse();
});

test('a value that records no time is expired', function (mixed $verified) : void {
	expect(SecondFactorPolicy::isExpired($verified, 604800, SECOND_FACTOR_NOW))->toBeTrue();
})->with([
	// auth_2fa.php stores true for an account without a second factor
	'true'  => [true],
	'false' => [false],
	'null'  => [null],
	'empty' => [''],
]);
