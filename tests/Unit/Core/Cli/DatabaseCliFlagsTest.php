<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
use Symfony\Component\Process\Process;

test('database utilities retain their flag aliases and defaults', function ($script, $arguments, $expected) {
	$process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/DatabaseCliFlags.php', $script, ...$arguments]);

	expect($process->run())->toBe(0)
		->and($process->getErrorOutput())->toBe('')
		->and(json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR))->toBe($expected);
})->with([
	['analyze', [], ['debug' => false, 'local' => false]],
	['analyze', ['--debug=1'], ['debug' => true, 'local' => false]],
	['analyze', ['--local=0'], ['debug' => false, 'local' => true]],
	['analyze', ['-d', '--local', '--local'], ['debug' => true, 'local' => true]],
	['repair', [], ['debug' => false, 'local' => false, 'rtables' => false, 'force' => false, 'dynamic' => false, 'form' => '']],
	['repair', ['--tables', '--dynamic', '-form', '--force', '--local', '--debug'], ['debug' => true, 'local' => true, 'rtables' => true, 'force' => true, 'dynamic' => true, 'form' => ' USE_FRM']],
	['repair', ['--form', '--debug=1'], ['debug' => true, 'local' => false, 'rtables' => false, 'force' => false, 'dynamic' => false, 'form' => ' USE_FRM']],
]);

test('database flags stop at the first help, version or error', function ($script, $arguments, $exit, $text) {
	$process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/DatabaseCliFlags.php', $script, ...$arguments]);

	expect($process->run())->toBe($exit)
		->and($process->getErrorOutput())->toBe('')
		->and($process->getOutput())->toContain($text)
		->and($process->getOutput())->not->toContain('"debug":');
})->with([
	['analyze', ['-H', '--invalid'], 0, 'usage: analyze_database.php'],
	['analyze', ['-h', '--mistake'], 0, 'usage: analyze_database.php'],
	['analyze', ['--help', '-V'], 0, 'usage: analyze_database.php'],
	['analyze', ['-V', '--invalid'], 0, 'Analyze Database Utility, Version test'],
	['analyze', ['-v', '--invalid'], 0, 'Analyze Database Utility, Version test'],
	['analyze', ['--version', '--help'], 0, 'Analyze Database Utility, Version test'],
	['analyze', ['--mistake=a=b', '-v'], 1, 'ERROR: Invalid Parameter --mistake=a=b'],
	['analyze', ['--tables', '--help'], 1, 'ERROR: Invalid Parameter --tables'],
	['repair', ['-v'], 0, 'Database Repair Utility, Version test'],
	['repair', ['--version'], 0, 'Database Repair Utility, Version test'],
	['repair', ['--help'], 0, 'usage: repair_database.php'],
	['repair', ['--mistake=a=b'], 1, 'ERROR: Invalid Parameter --mistake=a=b'],
]);
