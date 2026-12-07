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
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * cacti.sql shipped data_input_data rows for data templates it did not
 * include, and a data template created later with one of those ids inherited
 * SNMP fields of another input method.  The 1.3.0 cleanup runs for real
 * against an in-memory database, so a wrong join or column fails here rather
 * than during an upgrade.  It runs in a child process, which runs as the
 * installer without putting the rest of the suite into installer mode.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function upgrade_input_data_probe(string $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/Upgrade130InputDataProbe.php', [$scenario], true);
}

test('orphaned and inherited input data is removed, and every value a data source uses is kept', function () {
	expect(upgrade_input_data_probe('cleanup')['kept'])->toBe(['4:30', '10:1', '10:2', '11:1', '11:2', '12:20']);
});

test('a database without the input tables is left alone', function () {
	expect(upgrade_input_data_probe('no_tables')['kept'])->toHaveCount(11);
});

test('cacti.sql no longer ships input data for data templates it does not include', function () {
	expect(file_get_contents(CACTI_PATH_BASE . '/cacti.sql'))->not->toContain('INSERT INTO `data_input_data`')
		->and(file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php'))->toContain("\tupgrade_input_data_1_3_0();\n");
});
