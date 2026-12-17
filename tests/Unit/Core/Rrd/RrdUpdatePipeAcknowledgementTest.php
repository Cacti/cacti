<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/* Realtime graphs write through a pipe that discards RRDtool's replies, so updates sent there
 * cannot be acknowledged and must not be reported as failures (issue #9352). */

function rrdUpdatePipeAcknowledgement(string $mode, string $template = 'traffic_in') : array {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/Rrd/UpdatePipeAcknowledgement.php';
	exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr ' . escapeshellarg($fixture) . ' ' . escapeshellarg($mode) . ' ' . escapeshellarg($template), $output, $status);
	expect($status)->toBe(0, implode("\n", $output));

	return json_decode(implode("\n", $output), true, 512, JSON_THROW_ON_ERROR);
}

test('a write-only pipe applies every timestamp without an acknowledgement error', function () {
	$result = rrdUpdatePipeAcknowledgement('write-only');

	expect($result['count'])->toBe(3)
		->and($result['updated'])->toBe([1700000010, 1700000020, 1700000030])
		->and($result['lastupdate'])->toBe('1700000030: 3')
		->and($result['log'])->not->toContain('did not acknowledge');
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('an acknowledged pipe still applies every timestamp', function () {
	$result = rrdUpdatePipeAcknowledgement('acknowledged');

	expect($result['count'])->toBe(3)
		->and($result['updated'])->toBe([1700000010, 1700000020, 1700000030])
		->and($result['lastupdate'])->toBe('1700000030: 3')
		->and($result['log'])->toBe('');
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');

test('an acknowledged pipe still stops at an update RRDtool rejects', function () {
	$result = rrdUpdatePipeAcknowledgement('acknowledged', 'no_such_ds');

	expect($result['count'])->toBe(0)
		->and($result['updated'])->toBe([])
		->and($result['log'])->toContain('ERROR: RRDtool did not acknowledge the update for local_data_id: 7');
})->skip(!getenv('RRDTOOL_BINARY'), 'Set RRDTOOL_BINARY for the real RRDtool update');
