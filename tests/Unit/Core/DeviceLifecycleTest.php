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

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function device_lifecycle_probe(string $scenario): array {
	if ((getenv('PROCESS_DB_HOST') ?: (getenv('BOOST_DB_HOST') ?: '')) === '') {
		test()->markTestSkipped('no disposable MariaDB server; set PROCESS_DB_* or BOOST_DB_* to run this test.');
	}

	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Core/DeviceLifecycleProbe.php', [$scenario]);
}

test('sync to device template only adds the data queries the device does not have', function () {
	$result = device_lifecycle_probe('sync_template');

	expect($result['reindex'])->toBe([16 => 0, 70 => 0, 71 => 1])
		->and($result['calls']['run_data_query'])->toBe([71])
		->and($result['calls']['messages'])->toBe(['poller_down_2']);
});

test('the re-index method change ignores a data query the device does not have', function () {
	expect(device_lifecycle_probe('query_change')['calls'])->toBe([
		'dq_change' => [[82, 16, 0]],
	]);
});

test('a failed data query re-index is shown as failed on the device page', function () {
	$result = device_lifecycle_probe('reload_query');

	expect($result['failed'])->toBe([82 => [16 => true]])
		->and($result['empty'])->toBe([])
		->and($result['recovered'])->toBe([]);

	$host = file_get_contents(dirname(__DIR__, 3) . '/host.php');

	expect($host)->toContain("\$status = (isset(\$_SESSION['sess_dq_failed'][get_request_var('id')][\$item['id']]) ? 'fail' : 'success');")
		->and($host)->not->toContain("\$status = 'success';");
});