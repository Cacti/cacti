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

declare(strict_types = 1);

/*
 * cacti_cli_flags() reads the boolean flags of the legacy CLI scripts. Help,
 * version and a bad flag end the script, so each case runs in a child process
 * through the isolated probe and the test reads its verdict.
 */

require_once dirname(__DIR__, 3) . '/Helpers/IsolatedProbe.php';

/**
 * Run the probe with a list of script arguments.
 *
 * @param list<string> $arguments
 * @param list<string> $allowed
 *
 * @return array{flags: ?array<string, true>, exited: bool, output: string}
 */
function cli_flags_run(array $arguments, array $allowed = []) : array {
	return cacti_test_isolated_probe(
		dirname(__DIR__, 3) . '/Fixtures/Core/CliFlagsProbe.php',
		[json_encode($arguments), json_encode($allowed)]
	);
}

/**
 * Run the probe directly and return the exit status the script would have.
 *
 * @param list<string> $arguments
 * @param list<string> $allowed
 */
function cli_flags_status(array $arguments, array $allowed = []) : int {
	$pipes   = [];
	$process = proc_open(
		[PHP_BINARY, dirname(__DIR__, 3) . '/Fixtures/Core/CliFlagsProbe.php', json_encode($arguments), json_encode($allowed), 'raw'],
		[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
		$pipes
	);

	stream_get_contents($pipes[1]);
	fclose($pipes[1]);
	fclose($pipes[2]);

	return proc_close($process);
}

it('exits with status 1 for a bad flag and 0 for help, version and normal use', function () : void {
	expect(cli_flags_status(['--bogus'], ['--force']))->toBe(1)
		->and(cli_flags_status(['--help'], []))->toBe(0)
		->and(cli_flags_status(['-v'], []))->toBe(0)
		->and(cli_flags_status(['--force'], ['--force']))->toBe(0);
});

it('returns the allowed flags that were given and keeps going', function () : void {
	$run = cli_flags_run(['--force', '--quiet'], ['--force', '--quiet', '--other']);

	expect($run['exited'])->toBeFalse()
		->and($run['flags'])->toBe(['--force' => true, '--quiet' => true]);
});

it('returns no flags for no arguments', function () : void {
	$run = cli_flags_run([], ['--force']);

	expect($run['exited'])->toBeFalse()
		->and($run['flags'])->toBe([]);
});

it('treats -d and --debug as the same flag', function (string $spelling) : void {
	expect(cli_flags_run([$spelling])['flags'])->toBe(['--debug' => true]);
})->with(['short' => '-d', 'long' => '--debug']);

it('ignores a value attached to a flag', function () : void {
	$run = cli_flags_run(['--force=yes'], ['--force']);

	expect($run['flags'])->toBe(['--force' => true]);
});

it('prints the version and stops', function (string $spelling) : void {
	$run = cli_flags_run([$spelling, '--force'], ['--force']);

	expect($run['exited'])->toBeTrue()
		->and($run['output'])->toBe('VERSION' . PHP_EOL);
})->with(['--version', '-V', '-v']);

it('prints help and stops', function (string $spelling) : void {
	$run = cli_flags_run([$spelling], ['--force']);

	expect($run['exited'])->toBeTrue()
		->and($run['output'])->toBe('HELP' . PHP_EOL);
})->with(['--help', '-H', '-h']);

it('rejects an unknown flag with the flag name and the help text', function () : void {
	$run = cli_flags_run(['--bogus=1'], ['--force']);

	expect($run['exited'])->toBeTrue()
		->and($run['output'])->toBe('ERROR: Invalid Parameter --bogus=1' . PHP_EOL . PHP_EOL . 'HELP' . PHP_EOL);
});

it('does not accept a flag that the script did not list', function () : void {
	$run = cli_flags_run(['--force'], []);

	expect($run['exited'])->toBeTrue()
		->and($run['output'])->toContain('ERROR: Invalid Parameter --force');
});

it('acts on the arguments in order', function () : void {
	$run = cli_flags_run(['--help', '--bogus'], []);

	expect($run['output'])->toBe('HELP' . PHP_EOL);
});
