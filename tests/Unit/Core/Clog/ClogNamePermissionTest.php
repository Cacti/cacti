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
 * The user Log Viewer (clog_user.php) named every device, graph and data source in a
 * log line and matched its search on the description of every device, also those the
 * user may not view. A user now sees the id of an object the user may not view.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* runs each [function, arguments, admin] call of the Log Viewer as user 4 and returns the results */
function clog_name_probe(array ...$calls) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/ClogNamePermissionProbe.php', array(json_encode($calls)));
}

test('a user sees the name of an allowed device and the id of a denied one', function () {
	[$out] = clog_name_probe(array('clog_regex_device', array(array(' Device[1, 2]', ' Device[', '1, 2', ']')), false));

	expect($out)->toContain('>router-a</a>')
		->and($out)->toContain('>2</a>')
		->and($out)->not->toContain('secret-b');
});

test('a user sees graph, graph template and data source names only for what the user may view', function () {
	[$graphs, $ds, $gt] = clog_name_probe(
		array('clog_regex_graphs', array(array(' Graphs[10,20]', ' Graphs[', '10,20', ']')), false),
		array('clog_regex_datasource', array(array(' DS[100,200]', ' DS[', '100,200', ']')), false),
		array('clog_regex_graphtemplates', array(array(' GT[5,6]', ' GT[', '5,6', ']')), false)
	);

	expect($graphs)->toContain('router-a - Traffic, 20')
		->and($ds)->toContain('>router-a - Traffic</a>, ')
		->and($ds)->toContain(">200</a>")
		->and($ds . $graphs)->not->toContain('secret-b')
		->and($gt)->toContain('>Open Template</a>')
		->and($gt)->toContain('>6</a>');
});

test('a Log Viewer administrator sees every name', function () {
	[$out] = clog_name_probe(array('clog_regex_device', array(array(' Device[2]', ' Device[', '2', ']')), true));

	expect($out)->toContain('>secret-b</a>');
});

test('a user never sees the name of an unknown kind of object', function () {
	expect(clog_name_probe(array('clog_name_allowed', array('unknown', 1), false), array('clog_name_allowed', array('device', 1), false)))->toBe(array(false, true));
});

test('a user search matches the description of an allowed device only', function () {
	$file = dirname(__DIR__, 3) . '/fixtures/Core/clog_name_permission.log';

	[$denied, $allowed, $admin] = clog_name_probe(
		array('tail_file', array($file, 10, -1, 'secret-b', 1, 0), false),
		array('tail_file', array($file, 10, -1, 'router-a', 1, 0), false),
		array('tail_file', array($file, 10, -1, 'secret-b', 1, 0), true)
	);

	expect($denied)->toBe(array())
		->and(array_values($allowed))->toHaveCount(1)
		->and(array_values($admin))->toHaveCount(1);
});
