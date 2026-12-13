<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * 'Add Missing Data Sources' adds the Data Sources an RRDfile lacks with 'rrdtool tune' and retries
 * the update, on both the poller and the Boost update paths, only when the setting is enabled.
 */

test('missing Data Sources are added and the update retried only when the setting is enabled', function () : void {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/RrdAddMissingDataSource.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture) . ' 2>&1', $output, $status);

	expect($status)->toBe(0, implode("\n", $output))
		->and(implode("\n", $output))->toBe('{"passed":"rrd-add-missing-data-source"}');
});
