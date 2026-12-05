<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

test('the device CSV export leaves out the SNMP secrets and keeps every other column', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/HostExportCsv.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0)->and($errors)->toBe('');
	expect($output)->toContain('Host export CSV fixture passed');
});
