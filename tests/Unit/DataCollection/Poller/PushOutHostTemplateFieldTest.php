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
 * push_out_host() must still copy the device value into a host field when the
 * data template has no data_input_data row for it (an unchecked per-data source
 * value that was omitted when the template was saved).
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('a host field whose template row was omitted still follows the device', function () {
	if ((getenv('PROCESS_DB_HOST') ?: '') === '') {
		test()->markTestSkipped('no disposable MariaDB server; set PROCESS_DB_HOST, PROCESS_DB_USER and PROCESS_DB_PASSWORD to run this test.');
	}

	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/PushOutHostTemplateField.php');

	expect($result['value'])->toBe('192.0.2.77');
});

test('a host field filled in for the first time is not logged as a change, a real change names its data source', function () {
	if ((getenv('PROCESS_DB_HOST') ?: '') === '') {
		test()->markTestSkipped('no disposable MariaDB server; set PROCESS_DB_HOST, PROCESS_DB_USER and PROCESS_DB_PASSWORD to run this test.');
	}

	$result = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/PushOutHostTemplateField.php');

	expect($result['filled'])->toBe([])
		->and($result['changed'])->toBe(['WARNING: Poller Cache updated Device[1], DS[1], Field[hostname], Old[192.0.2.77], New[192.0.2.78]']);
});
