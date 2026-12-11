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
 * The MikroTik Wireless APs, Storage and Health Sensors data query scripts,
 * the Wireless Registrations script's unreported fields, and the
 * 'Test Data Source' check for a script server data query that returns U.
 * Each runs in a fixture process.
 */

test('the fixture passes', function ($fixture, $passed) {
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg(dirname(__DIR__, 2) . '/fixtures/Core/' . $fixture), $output, $status);

	expect($status)->toBe(0)
		->and(implode("\n", $output))->toBe('{"passed":"' . $passed . '"}');
})->with(array(
	'MikroTik data query scripts'      => array('MikrotikDataQueryScripts.php', 'mikrotik-data-query-scripts'),
	'data query U fails the data test' => array('DataQueryTestSource.php', 'data-query-test-source'),
));
