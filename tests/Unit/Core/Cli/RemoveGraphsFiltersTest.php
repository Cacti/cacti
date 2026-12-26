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
 * @return array{0: int, 1: string, 2: array{sql: ?string, values: ?list<mixed>, removed: ?list<int>}} status, output, and what it asked for
 */
function remove_graphs_run(string ...$words) : array {
	$fixture = dirname(__DIR__, 3) . '/Fixtures/Core/RemoveGraphsFilters.php';
	// The request coverage run keeps Xdebug on, so the script's lines are credited to cli/remove_graphs.php.
	$xdebug  = getenv('CACTI_PR_RAW_COVERAGE') === false || getenv('CACTI_PR_RAW_COVERAGE') === '' ? ['-d', 'xdebug.mode=off'] : [];
	$process = proc_open([PHP_BINARY, ...$xdebug, $fixture, ...$words], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = explode(PHP_EOL, trim((string) stream_get_contents($pipes[1])));
	$error   = (string) stream_get_contents($pipes[2]);
	$asked   = (string) array_pop($output);
	$status  = proc_close($process);

	expect($error)->toBe('');

	return [$status, implode(PHP_EOL, $output), json_decode($asked, true, 512, JSON_THROW_ON_ERROR)];
}

it('uses each filter', function (array $words, string $where, array $values) : void {
	[$status, , $asked] = remove_graphs_run('--force', ...$words);

	expect($asked)->toBe(['sql' => $where, 'values' => $values, 'removed' => [5]])
		->and($status)->toBe(0);
})->with([
	'a graph'             => [['--graph-id=5'], 'gl.id > 0 AND gl.id IN (?)', ['5']],
	'several graphs'      => [['--graph-id=5', '--graph-id=6'], 'gl.id > 0 AND gl.id IN (?,?)', ['5', '6']],
	'a graph of a device' => [['--host-id=3', '--graph-id=5'], 'gl.id > 0 AND gl.host_id IN (?) AND gl.id IN (?)', ['3', '5']],
	'templates'           => [['--graph-template-id=2', '--host-template-id=4'], 'gl.id > 0 AND h.host_template_id IN (?) AND gl.graph_template_id IN (?)', ['4', '2']],
	'titles'              => [['--graph-regex=^Load', '--graph-regex=a"\.b'], 'gl.id > 0 AND (gtg.title_cache RLIKE ? OR gtg.title_cache RLIKE ?)', ['^Load', 'a"\.b']],
	'all'                 => [['--all', '--graph-id=5'], 'gl.id > 0', []],
]);

it('removes the graphs whose title matches, and no other', function (string $pattern, ?array $removed) : void {
	$server = new PDO((string) getenv('CACTI_PROCESS_TEST_DSN'), getenv('CACTI_TEST_MYSQL_USER') ?: 'root', getenv('CACTI_TEST_MYSQL_PASS') ?: 'root', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
	$name   = 'cacti_remove_graphs_' . bin2hex(random_bytes(6));
	$server->exec("CREATE DATABASE $name");

	try {
		$server->exec("CREATE TABLE $name.graph_local (id INT, host_id INT, graph_template_id INT)");
		$server->exec("CREATE TABLE $name.graph_templates_graph (local_graph_id INT, title_cache VARCHAR(255))");

		foreach (['eth0.1', 'eth0x1', 'say "hi"', 'Traffic|in', 'a\b'] as $at => $title) {
			$server->exec("INSERT INTO $name.graph_local VALUES ($at + 1, 1, 1)");
			$server->prepare("INSERT INTO $name.graph_templates_graph VALUES ($at + 1, ?)")->execute([$title]);
		}

		putenv('CACTI_REMOVE_GRAPHS_DSN=' . getenv('CACTI_PROCESS_TEST_DSN') . ";dbname=$name");
		[$status, , $asked] = remove_graphs_run("--graph-regex=$pattern", '--force');
	} finally {
		putenv('CACTI_REMOVE_GRAPHS_DSN');
		$server->exec("DROP DATABASE $name");
	}

	expect($asked['removed'])->toBe($removed)
		->and($status)->toBe($removed === null ? 1 : 0);
})->with([
	'a backslash'            => ['eth0\.1', [1]],
	'a double quote'         => ['say "hi"', [3]],
	'an escaped bar'         => ['Traffic\|', [4]],
	'a backslash in a title' => ['a\\\\b', [5]],
	'no match'               => ['Users\|', null],
	'an invalid pattern'     => ['(', null],
])->skip((string) getenv('CACTI_PROCESS_TEST_DSN') === '', 'Set CACTI_PROCESS_TEST_DSN to a disposable server');

it('removes nothing when it does not understand a word', function (string $wrong, string ...$words) : void {
	[$status, $output, $asked] = remove_graphs_run('--host-id=3', '--force', ...$words);

	expect($asked)->toBe(['sql' => null, 'values' => null, 'removed' => null])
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
	expect(remove_graphs_run($word))->toMatchArray([0 => 0, 2 => ['sql' => null, 'values' => null, 'removed' => null]]);
})->with(['--version', '-V', '-v', '--help', '-H', '-h', '-vh']);
