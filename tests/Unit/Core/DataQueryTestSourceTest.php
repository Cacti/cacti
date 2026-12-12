<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * A Graph Template's 'Test Data Source' check rejects a script server data
 * query whose output is U, as it does for a script data source, so graph
 * creation skips indexes that would never have data.
 */

test('a script server data query that returns U fails the data source test', function () : void {
	$fixture = dirname(__DIR__, 2) . '/fixtures/Core/DataQueryTestSource.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture), $output, $status);

	expect($status)->toBe(0)
		->and(implode("\n", $output))->toBe('{"passed":"data-query-test-source"}');
});
