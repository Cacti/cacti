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

namespace CactiAutomationMonthlyScheduleFixture;

/*
 * calculateNextStart() built monthly candidate dates with the current year
 * only and returned false once every selected date had passed. The caller
 * then wrote date('Y-m-d H:i', false) = '1970-01-01', which the run check
 * read as long overdue and fired discovery every poller cycle. Two smaller
 * defects fed the same failure: the fourth-week label was misspelled 'forth'
 * (strtotime() returns false), and the false return was stored verbatim.
 */

require_once dirname(__DIR__, 3) . '/Helpers/SourceSlice.php';

$root = dirname(__DIR__, 4);

require_once $root . '/include/global_constants.php';

foreach (['api_automation_is_time_to_start', 'calculateNextStart', 'calculateNextStartForYear'] as $function) {
	cacti_fixture_source_function($root . '/lib/api_automation.php', $function, __NAMESPACE__);
}

function automation_debug(string $message) : void {
}

/** The clock the loaded functions read, so no result depends on the day the tests run. */
function time() : int {
	return $GLOBALS['monthly_now'];
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) ? count($value) : 0;
}

function db_fetch_row_prepared(string $sql, array $params = []) : array {
	return $GLOBALS['monthly_net'];
}

function db_execute_prepared(string $sql, array $params = []) : bool {
	$GLOBALS['monthly_writes'][] = $params;

	return true;
}

function monthly_net(array $values) : array {
	return $values + ['id' => 1, 'start_at' => '2026-01-01 09:00:00', 'next_start' => '0000-00-00 00:00:00',
		'month' => '1', 'day_of_month' => '15', 'monthly_week' => '4', 'monthly_day' => '1'];
}

beforeEach(function () {
	$GLOBALS['monthly_writes'] = [];
	$GLOBALS['monthly_now']    = mktime(12, 0, 0, 7, 27, 2026);
});

test('the fourth week of a month resolves to the fourth weekday', function () {
	$now  = mktime(12, 0, 0, 1, 1, 2027);
	$next = calculateNextStartForYear(monthly_net(['sched_type' => '5']), 2027, $now);

	// January 2027 has Sundays on the 3rd, 10th, 17th, 24th and 31st
	expect($next)->not->toBeFalse()
		->and(date('Y-m-d H:i', $next))->toBe('2027-01-24 09:00');
});

test('monthly candidates are built for the requested year', function () {
	$now = mktime(12, 0, 0, 1, 1, 2031);

	expect(date('Y-m-d', calculateNextStartForYear(monthly_net(['sched_type' => '4']), 2031, $now)))->toBe('2031-01-15')
		->and(date('Y-m-d', calculateNextStartForYear(monthly_net(['sched_type' => '4', 'day_of_month' => '32']), 2031, $now)))->toBe('2031-01-31')
		->and(date('Y-m-d', calculateNextStartForYear(monthly_net(['sched_type' => '5']), 2031, $now)))->toBe('2031-01-26');
});

test('a monthly schedule rolls into next year only when its date already passed', function (string $type, int $day, string $expected) {
	$GLOBALS['monthly_now'] = mktime(12, 0, 0, 7, $day, 2026);

	$next = calculateNextStart(monthly_net(['sched_type' => $type, 'month' => '7', 'day_of_month' => '1',
		'monthly_week' => '1', 'monthly_day' => '1']));

	// the first Sunday of July is the 5th in 2026 and the 4th in 2027
	expect($next)->not->toBeFalse()
		->and(date('Y-m-d H:i', $next))->toBe($expected);
})->with([
	'day of month, passed' => ['4', 27, '2027-07-01 09:00'],
	'week of month, passed' => ['5', 27, '2027-07-04 09:00'],
	'week of month, still ahead' => ['5', 2, '2026-07-05 09:00'],
]);

test('a schedule with no date to resolve leaves next_start alone', function () {
	$GLOBALS['monthly_net'] = monthly_net(['sched_type' => '4', 'month' => '']);

	expect(api_automation_is_time_to_start(1))->toBeFalse()
		->and($GLOBALS['monthly_writes'])->toBe([]);
});

test('a monthly schedule stores the next start it resolved', function () {
	$GLOBALS['monthly_net'] = monthly_net(['sched_type' => '4', 'month' => '1,2,3,4,5,6,7,8,9,10,11,12',
		'day_of_month' => '32', 'start_at' => '2026-01-01 23:59:00']);

	api_automation_is_time_to_start(1);

	expect($GLOBALS['monthly_writes'])->toHaveCount(1)
		->and($GLOBALS['monthly_writes'][0][0])->toBe('2026-07-31 23:59');
});

test('strtotime resolves the fourth weekday only with the corrected spelling', function () {
	expect(strtotime('fourth Sunday of January 2027'))->not->toBeFalse();
	expect((int) date('N', strtotime('fourth Sunday of January 2027')))->toBe(7);
	expect(strtotime('forth Sunday of January 2027'))->toBeFalse();
});
