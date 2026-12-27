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
 */

beforeEach(function (): void {
	rest_api_test_reset();
});

describe('token bucket', function () {
	it('allows a burst and then refuses', function () {
		$tokens = 3.0;
		$now    = 1000.0;
		$seen   = [];

		for ($i = 0; $i < 4; $i++) {
			[$ok, $tokens] = rest_api_bucket_step($tokens, $now, $now, 1 / 60, 3, 1);
			$seen[]        = $ok;
		}

		expect($seen)->toBe([true, true, true, false]);
	});

	it('refills at the configured rate but never above the burst', function () {
		[$ok, $left] = rest_api_bucket_step(0, 1000, 1030, 2, 50, 1);
		expect($ok)->toBeTrue();
		expect($left)->toBe(49.0);

		[$ok, $left] = rest_api_bucket_step(0, 1000, 1000.4, 1, 10, 1);
		expect($ok)->toBeFalse();
		expect($left)->toEqualWithDelta(0.4, 0.0001);
	});

	it('charges expensive requests more', function () {
		[$ok] = rest_api_bucket_step(9, 1000, 1000, 1, 100, 10);
		expect($ok)->toBeFalse();

		[$ok, $left] = rest_api_bucket_step(10, 1000, 1000, 1, 100, 10);
		expect($ok)->toBeTrue();
		expect($left)->toBe(0.0);
	});

	it('ignores clocks that move backwards', function () {
		[$ok, $left] = rest_api_bucket_step(5, 2000, 1000, 1, 10, 1);

		expect($ok)->toBeTrue();
		expect($left)->toBe(4.0);
	});
});

describe('graph time window', function () {
	it('accepts unix, now and relative times', function () {
		$now = 1800000000;

		expect(rest_api_parse_time(null, 123, $now))->toBe(123);
		expect(rest_api_parse_time('now', 0, $now))->toBe($now);
		expect(rest_api_parse_time('1799990000', 0, $now))->toBe(1799990000);
		expect(rest_api_parse_time('-1d', 0, $now))->toBe($now - 86400);
		expect(rest_api_parse_time('-6h', 0, $now))->toBe($now - 21600);
		expect(rest_api_parse_time('-2w', 0, $now))->toBe($now - 1209600);
	});

	it('rejects anything else', function (string $value) {
		expect(fn () => rest_api_parse_time($value, 0, 1800000000))->toThrow(Rest_Api_Error::class);
	})->with(['yesterday', '-1y', '+1d', '1; DROP TABLE host', '-']);
});

describe('the system limit', function () {
	it('gives the caller back what a request it refused would have cost', function () {
		$GLOBALS['rest_api_test_affected'] = [1, 0, 1];

		$result = rest_api_rate_check(7, 40.0);
		$costs  = [];

		foreach ($GLOBALS['rest_api_test_sql'] as [$sql, $params]) {
			if (str_contains($sql, 'SET tokens')) {
				$costs[] = [$params[5], $params[3]];
			}
		}

		expect([$result['allowed'], $result['level']])->toBe([false, 'system']);
		expect($costs)->toBe([['user:7', 40.0], ['system', 40.0], ['user:7', -40.0]]);
	});
});
