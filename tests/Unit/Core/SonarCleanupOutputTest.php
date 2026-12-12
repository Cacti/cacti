<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

test('the syslog lines, table headers, rule previews, field name lookup and --version option behave as the cleanup intends', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/fixtures/Core/SonarCleanupOutput.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0)->and($errors)->toBe('');
	expect(json_decode($output, true, 512, JSON_THROW_ON_ERROR)['passed'])->toBe(22);
});
