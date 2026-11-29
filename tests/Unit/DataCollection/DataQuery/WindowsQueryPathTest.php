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

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

test('Windows query paths select the intended script or report a rejection', function () {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/WindowsQueryPath.php';
	exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($fixture), $lines, $status);

	expect($status)->toBe(0);
});

test('test_data_source and update_poller_cache skip rejected Windows script paths', function () {
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/fixtures/Core/WindowsQueryPathCallers.php');

	$expectedValidArgs = '"C:\\Program Files (x86)\\Cacti\\scripts\\query.php" "prepend" "get" "out" "idx1"';
	$expectedServerArg = '"C:\\Program Files (x86)\\Cacti\\scripts\\query.php" ss_query "prepend" "get" "out" "idx1"';

	expect($verdict['test_data_source']['script_server_valid']['result'])->toBeTrue()
		->and($verdict['test_data_source']['script_server_valid']['commands'])->toHaveCount(1)
		->and($verdict['test_data_source']['script_server_valid']['commands'][0])->toContain('-q ' . $expectedValidArgs)
		->and($verdict['test_data_source']['script_server_invalid']['result'])->toBeFalse()
		->and($verdict['test_data_source']['script_server_invalid']['commands'])->toBe(array())
		->and($verdict['test_data_source']['script_query_valid']['result'])->toBeTrue()
		->and($verdict['test_data_source']['script_query_valid']['commands'])->toBe(array($expectedValidArgs))
		->and($verdict['test_data_source']['script_query_invalid']['result'])->toBeFalse()
		->and($verdict['test_data_source']['script_query_invalid']['commands'])->toBe(array());

	expect($verdict['update_poller_cache']['script_server_valid']['items'])->toHaveCount(1)
		->and($verdict['update_poller_cache']['script_server_valid']['items'][0]['arg1'])->toBe($expectedServerArg)
		->and($verdict['update_poller_cache']['script_server_invalid']['items'])->toBe(array())
		->and($verdict['update_poller_cache']['script_server_invalid']['recorded'])->toBe(array())
		->and($verdict['update_poller_cache']['script_query_valid']['items'])->toHaveCount(1)
		->and($verdict['update_poller_cache']['script_query_valid']['items'][0]['arg1'])->toBe($expectedValidArgs)
		->and($verdict['update_poller_cache']['script_query_invalid']['items'])->toBe(array())
		->and($verdict['update_poller_cache']['script_query_invalid']['recorded'])->toBe(array());
});
