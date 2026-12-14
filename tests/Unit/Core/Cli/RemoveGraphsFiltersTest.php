<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

/**
 * Run cli/remove_graphs.php without a database.
 *
 * @return array{0: int, 1: string, 2: array{sql: ?string, removed: ?list<int>}} status, output, and what it asked for
 */
function remove_graphs_run(string ...$words) : array {
	$fixture = dirname(__DIR__, 3) . '/fixtures/Core/RemoveGraphsFilters.php';
	$process = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', $fixture, ...$words], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = explode(PHP_EOL, trim((string) stream_get_contents($pipes[1])));
	$error   = (string) stream_get_contents($pipes[2]);
	$asked   = (string) array_pop($output);
	$status  = proc_close($process);

	expect($error)->toBe('');

	return [$status, implode(PHP_EOL, $output), json_decode($asked, true, 512, JSON_THROW_ON_ERROR)];
}

it('uses each filter', function (array $words, string $where) : void {
	[$status, , $asked] = remove_graphs_run('--force', ...$words);

	expect($asked)->toBe(['sql' => $where, 'removed' => [5]])
		->and($status)->toBe(0);
})->with([
	'a graph'             => [['--graph-id=5'], 'gl.id > 0 AND gl.id IN (5)'],
	'several graphs'      => [['--graph-id=5', '--graph-id=6'], 'gl.id > 0 AND gl.id IN (5,6)'],
	'a graph of a device' => [['--host-id=3', '--graph-id=5'], 'gl.id > 0 AND gl.host_id IN (3) AND gl.id IN (5)'],
	'a title'             => [['--graph-regex=^Load'], 'gl.id > 0 AND (title_cache RLIKE "^Load")'],
	'all'                 => [['--all', '--graph-id=5'], 'gl.id > 0'],
]);

it('removes nothing when it does not understand a word', function (string $wrong, string ...$words) : void {
	[$status, $output, $asked] = remove_graphs_run('--host-id=3', '--force', ...$words);

	expect($asked)->toBe(['sql' => null, 'removed' => null])
		->and($output)->toStartWith("ERROR: Invalid Argument: ($wrong)" . PHP_EOL)
		->and($status)->toBe(1);
})->with([
	'a typing error'         => ['--graph-templateid=4', '--graph-templateid=4'],
	'a word without dashes'  => ['x', 'x', '--graph-id=5'],
	'a value after a space'  => ['--graph-id', '--graph-id', '5'],
	'a regex without value'  => ['--graph-regex', '--graph-regex'],
	'an empty regex'         => ['--graph-regex=', '--graph-regex='],
	'two dashes'             => ['--', '--', '--graph-id=5'],
	'a value for a flag'     => ['--preserve=1', '--preserve=1'],
	'a value for --force'    => ['--force=no', '--force=no'],
	'--force without one'    => ['--force=', '--force='],
	'a value for --all'      => ['--all=0', '--all=0'],
	'--all without one'      => ['--all=', '--all='],
]);

it('still shows its version and its help', function (string $word) : void {
	expect(remove_graphs_run($word))->toMatchArray([0 => 0, 2 => ['sql' => null, 'removed' => null]]);
})->with(['--version', '-V', '-v', '--help', '-H', '-h', '-vh']);
