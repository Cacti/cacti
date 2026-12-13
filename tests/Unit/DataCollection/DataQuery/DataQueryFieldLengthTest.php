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

test('a data query field length that is not a number leaves the field whole instead of failing', function () {
	$res = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/DataQueryFieldLengthProbe.php');

	expect($res['number'])->toBe('Traffic - Gigabit')
		->and($res['zero'])->toBe('Traffic - GigabitEthernet0/1')
		->and($res['text'])->toBe('Traffic - GigabitEthernet0/1')
		->and($res['empty'])->toBe('Traffic - GigabitEthernet0/1');
});
