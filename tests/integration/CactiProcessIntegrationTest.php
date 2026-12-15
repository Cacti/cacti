<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
*/

require_once __DIR__ . '/../../lib/Process/CactiProcess.php';

test('Integration: CactiProcess::capture executes echo successfully', function () {
	$process = \Cacti\Process\CactiProcess::capture(['echo', '-n', 'cacti-ok']);
	expect($process->exitCode())->toBe(0);
	expect($process->stdout())->toBe('cacti-ok');
});

test('Integration: CactiProcess::capture captures stderr separately', function () {
	$process = \Cacti\Process\CactiProcess::capture(['sh', '-c', 'echo err >&2; echo out']);
	expect($process->stdout())->toContain('out');
	expect($process->stderr())->toContain('err');
});

test('Integration: CactiProcess passes explicit environment values separately from argv', function () {
	$label  = bin2hex(random_bytes(8));
	$result = \Cacti\Process\CactiProcess::capture(
		[PHP_BINARY, '-r', 'echo json_encode([getenv("CACTI_LABEL"), $argv]);'],
		['env' => ['CACTI_LABEL' => $label]]
	);
	[$received, $argv] = json_decode($result->stdout(), true, flags: JSON_THROW_ON_ERROR);
	expect($received)->toBe($label)->and($argv)->not->toContain($label);
});

test('Integration: an unavailable executable produces a process error', function () {
	expect(fn () => \Cacti\Process\CactiProcess::capture(['/nonexistent/binary/cacti_test_xyz']))
		->toThrow(\Cacti\Process\CactiProcessException::class);
});
