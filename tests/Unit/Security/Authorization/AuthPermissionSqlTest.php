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
 * Executes the SQL of the permission listings against MariaDB. The probe
 * builds the database from cacti.sql and describes the users and items.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

function auth_permission_sql_probe(string $scenario) : array {
	if ((getenv('PROCESS_DB_HOST') ?: (getenv('BOOST_DB_HOST') ?: '')) === '') {
		test()->markTestSkipped('no disposable MariaDB server; set PROCESS_DB_* or BOOST_DB_* to run this test.');
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/AuthPermissionSqlProbe.php', [$scenario]);
}

test('the branch list runs with the filters of the report editor in both authentication modes', function () : void {
	$all    = ['Branch: Empty', 'Branch: Holds a device', 'Branch: Holds a graph', 'Device: dev2'];
	$single = [['Branch: Holds a device'], 1];

	expect(auth_permission_sql_probe('branches'))->toBe([
		// an unrestricted user is also offered the disabled device dev3 here, which the
		// listing without authentication leaves out (deferred: needs user decision)
		'auth 1 user 1 gt.id=1'                => [array_merge($all, ['Device: dev3']), 5],
		'auth 1 user 1 gt.id=1 AND gti.id=21'  => $single,
		'auth 1 user 5 gt.id=1'                => [['Branch: Holds a device', 'Branch: Holds a graph', 'Device: dev2'], 3],
		'auth 1 user 5 gt.id=1 AND gti.id=21'  => $single,
		'auth 1 user -1 gt.id=1'               => [$all, 4],
		'auth 1 user -1 gt.id=1 AND gti.id=21' => $single,
		'auth 0 user 1 gt.id=1'                => [$all, 4],
		'auth 0 user 1 gt.id=1 AND gti.id=21'  => $single,
		'auth 0 user 5 gt.id=1'                => [$all, 4],
		'auth 0 user 5 gt.id=1 AND gti.id=21'  => $single,
		'auth 0 user -1 gt.id=1'               => [$all, 4],
		'auth 0 user -1 gt.id=1 AND gti.id=21' => $single,
	]);
});

test('the guest account id and the session user id compare as the same type', function () : void {
	// PDO MySQL returns integer columns as integers since PHP 8.1, so the strict
	// comparisons with get_guest_account() hold on every PHP version 1.2.x supports
	expect(auth_permission_sql_probe('guest_type'))->toBe(['guest' => 3, 'session' => 3, 'same' => true, 'php_version' => true]);
});

test('a device exception of a default-allow device policy hides the graphs without a device', function () : void {
	// h.id NOT IN (...) is NULL for a graph without a device, so the first device
	// exception hides graph 3 in the restrictive and device-based methods. Showing
	// it would widen what the user may view (deferred: needs user decision).
	expect(auth_permission_sql_probe('hostless_graphs'))->toBe([
		'graph_auth_method 2, no device exception' => [1, 2, 3],
		'graph_auth_method 2, device 3 excepted'   => [1],
		'graph_auth_method 3, no device exception' => [1, 2, 3],
		'graph_auth_method 3, device 3 excepted'   => [1],
	]);
});
