<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

/*
 * include/themes/midwinter/update_hash.php rewrites the cache-busting hashes of
 * the theme's @import lines. tests/fixtures/Core/MidwinterUpdateHash.php runs it
 * unchanged against a scratch copy of the stylesheets.
 */

function midwinter_update_hash_probe(string $mode) : array {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/MidwinterUpdateHash.php', $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	expect(is_resource($process))->toBeTrue();
	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	return [proc_close($process), $output, $errors];
}

test('the Midwinter hash script hashes every @import form and leaves missing files alone', function () {
	[$status, $output, $errors] = midwinter_update_hash_probe('cli');

	expect($status)->toBe(0)->and($errors)->toBe('')->and($output)->toBe('passed' . PHP_EOL);
});

test('the Midwinter hash script refuses to run outside the command line', function () {
	[$status, $output, $errors] = midwinter_update_hash_probe('web');

	expect($status)->toBe(0)->and($errors)->toBe('')->and($output)->toBe('passed' . PHP_EOL);
});
