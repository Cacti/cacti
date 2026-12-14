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
 * The device defaults on the settings page offer only the Availability
 * methods a new device can use.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function settings_availability_default_probe($value) {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/SettingsAvailabilityDefaultProbe.php', array(json_encode(array('value' => $value))));
}

test('Stream Device is not offered as the Availability default of new devices', function () {
	expect(settings_availability_default_probe('2'))->toBe(array(0, 1, 2, 3))
		->and(settings_availability_default_probe(false))->toBe(array(0, 1, 2, 3));
});

test('a Stream Device default saved before is still shown, so a save keeps it', function () {
	expect(settings_availability_default_probe('7'))->toBe(array(0, 1, 2, 3, 7));
});
