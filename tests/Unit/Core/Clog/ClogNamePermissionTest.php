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

require_once dirname(__DIR__, 3) . '/fixtures/Core/ClogNamePermissionProbe.php';

beforeEach(function () {
	$GLOBALS['clog_probe_admin'] = false;
	$_SESSION['sess_user_id']    = 4;
});

afterEach(function () {
	unset($_SESSION['sess_user_id']);
});

test('a user sees the name of an allowed device and the id of a denied one', function () {
	$out = CactiClogNamePermission\clog_regex_device(array(' Device[1, 2]', ' Device[', '1, 2', ']'));

	expect($out)->toContain('>router-a</a>')
		->and($out)->toContain('>2</a>')
		->and($out)->not->toContain('secret-b');
});

test('a user sees graph, graph template and data source names only for what the user may view', function () {
	$graphs = CactiClogNamePermission\clog_regex_graphs(array(' Graphs[10,20]', ' Graphs[', '10,20', ']'));
	$ds     = CactiClogNamePermission\clog_regex_datasource(array(' DS[100,200]', ' DS[', '100,200', ']'));
	$gt     = CactiClogNamePermission\clog_regex_graphtemplates(array(' GT[5,6]', ' GT[', '5,6', ']'));

	expect($graphs)->toContain('router-a - Traffic, 20')
		->and($ds)->toContain('>router-a - Traffic</a>, ')
		->and($ds)->toContain(">200</a>")
		->and($ds . $graphs)->not->toContain('secret-b')
		->and($gt)->toContain('>Open Template</a>')
		->and($gt)->toContain('>6</a>');
});

test('a Log Viewer administrator sees every name', function () {
	$GLOBALS['clog_probe_admin'] = true;

	expect(CactiClogNamePermission\clog_regex_device(array(' Device[2]', ' Device[', '2', ']')))->toContain('>secret-b</a>');
});

test('a user search matches the description of an allowed device only', function () {
	$file  = dirname(__DIR__, 3) . '/fixtures/Core/clog_name_permission.log';
	$page  = 1;
	$total = 0;

	$denied  = CactiClogNamePermission\tail_file($file, 10, -1, 'secret-b', $page, $total);
	$allowed = CactiClogNamePermission\tail_file($file, 10, -1, 'router-a', $page, $total);

	$GLOBALS['clog_probe_admin'] = true;
	$admin = CactiClogNamePermission\tail_file($file, 10, -1, 'secret-b', $page, $total);

	expect($denied)->toBe(array())
		->and(array_values($allowed))->toHaveCount(1)
		->and(array_values($admin))->toHaveCount(1);
});
