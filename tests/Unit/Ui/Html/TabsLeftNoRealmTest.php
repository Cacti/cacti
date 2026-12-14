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
 * A user with only the Update Profile realm has none of the main tabs, and every page
 * raised "foreach() argument must be of type array|object, null given" twice.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function tabs_left_probe(array $realms) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/TabsLeftProbe.php', array(json_encode($realms)));
}

test('a user without any main tab gets an empty tab bar and no warning', function () {
	$result = tabs_left_probe(array(20));

	expect($result['warnings'])->toBe(array())
		->and($result['output'])->toContain("<ul role='tablist'>")
		->and($result['output'])->not->toContain('tab-graphs');
});

test('a user with the View Graphs realm still gets the Graphs tab', function () {
	$result = tabs_left_probe(array(7, 20));

	expect($result['warnings'])->toBe(array())
		->and($result['output'])->toContain("id='tab-graphs'");
});
