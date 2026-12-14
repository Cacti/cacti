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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

test('the log date format uses the setting defaults until the date settings are saved', function () {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/DateTimeFormatProbe.php');

	expect($res['unsaved'])->toBe('Y-m-d H:i:s')
		->and($res['empty'])->toBe('Y-m-d H:i:s')
		->and($res['month_first'])->toBe('m/d/Y H:i:s')
		->and($res['day_dot'])->toBe('d.m.Y H:i:s')
		->and($res['bad_char'])->toBe('Y-m-d H:i:s');
});
