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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('audit upgrades call one plugin callback and prefer the alternate when present', function ($scenario, $called) {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AuditPluginUpgrade.php', [$scenario]))->toBe([$called]);
})->with([['upgrade-standard', 'standard'], ['upgrade-both', 'alternate'], ['upgrade-contract', 'contract 1.0 2.0']]);

test('a plugin upgrade step that fails is logged and does not end the audit', function ($scenario, $events, $warning) {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AuditPluginUpgrade.php', [$scenario]))
		->toBe([...$events, 'WARNING: The upgrade function of Plugin demo ' . $warning]);
})->with([
	['upgrade-contract-refused', ['contract 1.0 2.0'], 'reported a failure.'],
	['upgrade-throws', [], 'stopped with an error.'],
	['upgrade-unknown', [], 'must take no arguments or the old and new versions.'],
]);

test('a standard plugin upgrade needs a target version in INFO', function ($scenario) {
	expect(cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AuditPluginUpgrade.php', [$scenario]))
		->toBe(['WARNING: The upgrade function of Plugin demo needs a valid version in INFO.']);
})->with(['missing-version', 'array-version', 'blank-version']);
