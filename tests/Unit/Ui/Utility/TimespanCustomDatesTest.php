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
