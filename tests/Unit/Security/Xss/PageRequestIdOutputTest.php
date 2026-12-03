<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

test('page sinks print request ids as integers in HTML and JavaScript', function () {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', dirname(__DIR__, 4) . '/tests/fixtures/Core/PageRequestIdOutput.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);
	expect(proc_close($process))->toBe(0);

	$verdict = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

	expect($verdict['failures'])->toBe([])
		->and($verdict['passed'])->toBe(30);
});
