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

namespace CactiAutomationScheduleEmptyListFixture;

/*
 * The month, day and week columns of automation_networks default to NULL.
 * A monthly schedule with one of them unset has no start date instead of
 * raising PHP 8.1+ deprecations and building a date from an unset month.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

cacti_fixture_source_function(dirname(__DIR__, 4) . '/lib/api_automation.php', 'calculateNextStartForYear', __NAMESPACE__);

function automation_debug(string $message) : void {
}

function monthly_net(array $values) : array {
	return $values + ['start_at' => '2026-01-01 09:00:00', 'month' => '1', 'day_of_month' => '15',
		'monthly_week' => '1', 'monthly_day' => '2'];
}

/* any deprecation, notice or warning fails the test */
beforeEach(function () {
	set_error_handler(static function (int $errno, string $errstr) : bool {
		throw new \ErrorException($errstr, 0, $errno);
	});
});

afterEach(function () {
	restore_error_handler();
});

test('a monthly schedule with an unset list has no start date', function (string $type, string $column, ?string $value) {
	$now = mktime(12, 0, 0, 1, 1, 2026);

	expect(calculateNextStartForYear(monthly_net(['sched_type' => $type, $column => $value]), 2026, $now))->toBeFalse();
})->with([
	'day of month, months NULL'  => ['4', 'month', null],
	'day of month, months empty' => ['4', 'month', ''],
	'day of month, days NULL'    => ['4', 'day_of_month', null],
	'week of month, months NULL' => ['5', 'month', null],
	'week of month, weeks NULL'  => ['5', 'monthly_week', null],
	'week of month, days NULL'   => ['5', 'monthly_day', null],
]);

test('a complete monthly schedule still resolves its next start', function () {
	$now = mktime(12, 0, 0, 1, 1, 2026);

	expect(date('Y-m-d H:i', calculateNextStartForYear(monthly_net(['sched_type' => '4']), 2026, $now)))->toBe('2026-01-15 09:00')
		->and(date('Y-m-d H:i', calculateNextStartForYear(monthly_net(['sched_type' => '5']), 2026, $now)))->toBe('2026-01-05 09:00');
});
