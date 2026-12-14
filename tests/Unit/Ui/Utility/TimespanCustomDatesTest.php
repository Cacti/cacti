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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

beforeAll(function () {
	$GLOBALS['timespan_custom_dates'] = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TimespanCustomDatesProbe.php');
});

test('a custom date that can not be read keeps the previous range and says so', function () {
	expect($GLOBALS['timespan_custom_dates']['unreadable'])->toBe([
		'date1'    => '2026-12-12 00:00',
		'begin'    => 1797033600,
		'custom'   => null,
		'messages' => ['custom_dates'],
	]);
});

test('a readable custom date range becomes the custom range', function () {
	$res = $GLOBALS['timespan_custom_dates']['readable'];

	expect($res['date1'])->toBe('2026-12-12 08:00')
		->and($res['begin'])->toBe(strtotime('2026-12-12 08:00'))
		->and($res['custom'])->toBe(1)
		->and($res['messages'])->toBe([]);
});

function timespan_preferences_probe(array $scenario) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TimespanPreferencesProbe.php', array(json_encode($scenario)));
}

test('a daily shift that crosses midnight ends on the next day', function () {
	$night   = array('day_shift_start' => '22:00', 'day_shift_end' => '06:00');
	$evening = timespan_preferences_probe(array('now' => '2026-12-13 23:20', 'preset' => 20, 'settings' => $night));
	$morning = timespan_preferences_probe(array('now' => '2026-12-13 03:00', 'preset' => 20, 'settings' => $night));
	$day     = timespan_preferences_probe(array('now' => '2026-12-13 23:20', 'preset' => 20));

	expect(array($evening['begin'], $evening['end']))->toBe(array('2026-12-13 22:00', '2026-12-14 06:00'))
		->and(array($morning['begin'], $morning['end']))->toBe(array('2026-12-12 22:00', '2026-12-13 06:00'))
		->and(array($day['begin'], $day['end']))->toBe(array('2026-12-13 07:00', '2026-12-13 18:00'));
});

test('a range that ends before it begins is replaced by the default range', function () {
	$result = timespan_preferences_probe(array('now' => '2026-12-13 23:20', 'settings' => array('default_timespan' => 22),
		'session' => array('sess_current_timespan' => 0, 'sess_current_date1' => '2026-12-13 10:00', 'sess_current_date2' => '2026-12-13 12:00', 'custom' => 1),
		'request' => array('date1' => '2026-12-13 12:00', 'date2' => '2026-12-13 10:00')));

	expect($result)->toBe(array('begin' => '2026-12-07 00:00', 'end' => '2026-12-13 23:59', 'timespan' => 22));
});

test('the first graph page of a session keeps the preset named in the link', function () {
	$linked = timespan_preferences_probe(array('now' => '2026-12-13 23:20', 'request' => array('predefined_timespan' => '22')));
	$plain  = timespan_preferences_probe(array('now' => '2026-12-13 23:20'));

	expect($linked['timespan'])->toBe('22')
		->and($linked['begin'])->toBe('2026-12-07 00:00')
		->and($plain['timespan'])->toBe(7);
});

test('a shift right that may not reach the future stops at now and keeps the length of the range', function () {
	$scenario = array('now' => '2026-12-13 23:20',
		'session'  => array('sess_current_timespan' => 7, 'sess_current_date1' => '2026-12-12 23:20', 'sess_current_date2' => '2026-12-13 23:20',
			'sess_current_timespan_begin_now' => strtotime('2026-12-12 23:20 UTC'), 'sess_current_timespan_end_now' => strtotime('2026-12-13 23:20 UTC'), 'custom' => 0),
		'request'  => array('date1' => '2026-12-12 23:20', 'date2' => '2026-12-13 23:20', 'move_right_x' => '1'));

	$future = timespan_preferences_probe($scenario);
	$now    = timespan_preferences_probe($scenario + array('settings' => array('allow_graph_dates_in_future' => '')));

	expect(array($future['begin'], $future['end']))->toBe(array('2026-12-13 23:20', '2026-12-14 23:20'))
		->and(array($now['begin'], $now['end']))->toBe(array('2026-12-12 23:20', '2026-12-13 23:20'));
});
