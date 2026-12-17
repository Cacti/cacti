<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

/**
 * Run Pest in its own process on a throwaway test directory.
 *
 * @param array<string,string> $files The test files to create, by name.
 * @param array<int,string>    $args  Extra Pest arguments.
 *
 * @return array{int,string} The process status and its combined output.
 */
function run_completion_guard_pest(array $files, array $args = []) : array {
	$root = dirname(__DIR__, 3);
	$dir  = sys_get_temp_dir() . '/cacti-run-guard-' . bin2hex(random_bytes(6));

	mkdir($dir, 0700);
	file_put_contents($dir . '/phpunit.xml', '<phpunit bootstrap="' . $root . '/tests/bootstrap-unit.php"><testsuites><testsuite name="Guard"><directory>.</directory></testsuite></testsuites></phpunit>');

	foreach ($files as $name => $code) {
		file_put_contents($dir . '/' . $name, "<?php\n" . $code);
	}

	$process = proc_open(
		[PHP_BINARY, '-d', 'memory_limit=-1', $root . '/include/vendor/bin/pest', '--configuration=' . $dir . '/phpunit.xml', '--colors=never', ...$args],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes,
		$dir
	);

	$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	$status = proc_close($process);

	foreach ($files as $name => $code) {
		unlink($dir . '/' . $name);
	}

	unlink($dir . '/phpunit.xml');
	rmdir($dir);

	return [$status, $output];
}

$cases = [
	'exit in a test'              => ["test('ends the run', function () { exit(0); });"],
	'exit when the file loads'    => ["exit(0);\ntest('never reached', function () { expect(true)->toBeTrue(); });"],
	'exit in a Pest dataset'      => ["test('uses a dataset', function (\$value) { expect(\$value)->toBe(1); })->with(function () { exit(0); });"],
	'exit in a PHPUnit provider'  => ["final class ProviderExitTest extends PHPUnit\\Framework\\TestCase {\n\tpublic static function values() : array { exit(0); }\n\t#[PHPUnit\\Framework\\Attributes\\DataProvider('values')]\n\tpublic function testValue(int \$value) : void { \$this->assertSame(1, \$value); }\n}"],
];

foreach ($cases as $name => [$code]) {
	test('a run fails when it ends early: ' . $name, function () use ($code) {
		[$status, $output] = run_completion_guard_pest(['GuardTest.php' => $code]);

		expect($status)->not->toBe(0)
			->and($output)->toContain('ended before PHPUnit reported its result');
	});
}

test('a run that completes still passes and lists tests', function () {
	$files = ['GuardTest.php' => "test('passes', function () { expect(true)->toBeTrue(); });"];

	expect(run_completion_guard_pest($files)[0])->toBe(0)
		->and(run_completion_guard_pest($files, ['--list-tests'])[0])->toBe(0)
		->and(run_completion_guard_pest($files, ['--list-suites'])[0])->toBe(0);
});

test('the guard stays quiet when Pest finds no tests to run', function () {
	$files = ['GuardTest.php' => "test('passes', function () { expect(true)->toBeTrue(); });"];

	[$status, $output] = run_completion_guard_pest($files, ['--filter=nothing-matches']);

	// Pest 4 itself exits 1 when a filter matches nothing.
	expect($status)->toBe(1)
		->and($output)->toContain('No tests found')
		->not->toContain('ended before PHPUnit reported its result');
});

test('a parallel run passes when it completes', function () {
	[$status, $output] = run_completion_guard_pest(['GuardTest.php' => "test('passes', function () { expect(true)->toBeTrue(); });"], ['--parallel', '--processes=2']);

	expect($status)->toBe(0, $output)
		->and($output)->toContain('1 passed');
});

test('a parallel run fails when a worker ends early', function () {
	[$status] = run_completion_guard_pest(['GuardTest.php' => "test('ends the run', function () { exit(0); });"], ['--parallel', '--processes=2']);

	expect($status)->not->toBe(0);
});

test('a forked child that exits on its own does not fail the run', function () {
	$code = "test('forks', function () {\n\t\$pid = pcntl_fork();\n\tif (\$pid === 0) { exit(0); }\n\tpcntl_waitpid(\$pid, \$status);\n\texpect(pcntl_wexitstatus(\$status))->toBe(0);\n});";

	[$status, $output] = run_completion_guard_pest(['GuardTest.php' => $code]);

	expect($status)->toBe(0, $output);
})->skip(!function_exists('pcntl_fork'), 'pcntl is not available');

test('a child process that only loads the test bootstrap may exit', function () {
	$bootstrap = dirname(__DIR__, 2) . '/bootstrap-unit.php';
	$code      = "test('spawns a probe', function () {\n\t\$status = 1;\n\texec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('require ' . var_export('" . $bootstrap . "', true) . '; exit(0);'), \$out, \$status);\n\texpect(\$status)->toBe(0);\n});";

	[$status, $output] = run_completion_guard_pest(['GuardTest.php' => $code]);

	expect($status)->toBe(0, $output);
});

test('a script that loads the bootstrap works without PHPUnit', function () {
	// A production install, such as the OpenID Connect e2e container, has no development packages.
	$code    = 'require $argv[1]; Cacti\Tests\Helpers\RunCompletionGuard::arm(); print "continued";';
	$process = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__, 2) . '/Helpers/RunCompletionGuard.php'], [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
	$output  = stream_get_contents($pipes[1]);
	fclose($pipes[1]);

	expect(proc_close($process))->toBe(0)
		->and($output)->toBe('continued');
});
