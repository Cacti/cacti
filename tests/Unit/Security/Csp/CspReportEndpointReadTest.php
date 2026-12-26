<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/* The validator tests pass a body straight to the function, so they cannot
 * see how much of the request the entry point reads. These run the entry
 * point in a child process. */
test('endpoint applies the 16 KB limit to the request body', function (int $bytes, int $status, string $reason) {
	$response = cacti_test_isolated_probe(dirname(__DIR__, 3) . '/Fixtures/Core/CspReportEndpointRead.php', [$bytes]);

	expect($response)->toBe(['status' => $status, 'body' => $reason]);
})->with([
	'at the limit'       => [16384, 204, ''],
	'one byte over'      => [16385, 400, 'Body exceeds size limit'],
	'far over the limit' => [65536, 400, 'Body exceeds size limit'],
]);
