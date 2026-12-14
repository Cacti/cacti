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
 * The form helpers, header box, report tabs, device drilldown, filter script and
 * login failure page encode what they print, and the login failure and real-time
 * graph error pages declare the document language and direction.
 * tests/fixtures/Core/EscapingSinks.php renders each with markup in every value,
 * in its own process so the changed-line coverage gates can measure it.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('the escaping sinks fixture passes every check', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/EscapingSinks.php');

	expect($verdict['passed'])->toBe(17);
});
