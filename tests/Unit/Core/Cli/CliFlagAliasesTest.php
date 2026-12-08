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

/*
 * splice_rrd.php, poller_automation.php and poller_commands.php accept the
 * help and version flags in both cases, like the other commands. The probe runs
 * each command's argument loop with the handlers replaced, so the flags are
 * checked without a database.
 */

function cli_flag_alias_probe(string $script, string $flag) : array {
	$pipes   = [];
	$process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/fixtures/Core/CliFlagAliases.php', $script, $flag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

	expect($process)->not->toBeFalse();

	$output = stream_get_contents($pipes[1]);
	$errors = stream_get_contents($pipes[2]);

	fclose($pipes[1]);
	fclose($pipes[2]);

	return ['status' => proc_close($process), 'output' => $output, 'errors' => $errors];
}

test('every case of the version and help flags reaches its handler', function (string $script, string $flag, string $handler) {
	$result = cli_flag_alias_probe($script, $flag);

	expect($result['status'])->toBe(0, $result['errors'])
		->and($result['output'])->toBe(json_encode(['handler' => $handler]));
})->with(function () {
	foreach (['splice_rrd', 'poller_automation', 'poller_commands'] as $script) {
		foreach (['-v' => 'version', '-V' => 'version', '--version' => 'version', '-h' => 'help', '-H' => 'help', '--help' => 'help'] as $flag => $handler) {
			yield "$script $flag" => [$script, $flag, $handler];
		}
	}
});

test('an unknown flag is still refused', function (string $script) {
	$result = cli_flag_alias_probe($script, '--no-such-flag');

	expect($result['status'])->toBe(1, $result['errors'])
		->and($result['output'])->toContain('{"handler":"help"}');
})->with(['splice_rrd', 'poller_automation', 'poller_commands']);
