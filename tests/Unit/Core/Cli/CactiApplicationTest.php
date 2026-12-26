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

use Cacti\Console\CactiApplication;
use Cacti\Console\Command\LegacyScriptCommand;
use Cacti\Console\LegacyCommandMap;

require_once dirname(__DIR__, 3) . '/Helpers/ConsoleRun.php';

mutates(CactiApplication::class);

it('registers every executable legacy CLI script exactly once', function (): void {
	$root         = dirname(__DIR__, 4);
	$non_commands = ['cacti', 'index'];
	$scripts      = array_map(
		static fn (string $path): string => basename($path, '.php'),
		glob($root . '/cli/*.php') ?: []
	);

	$mapped     = array_keys(LegacyCommandMap::commands());
	$missing    = array_values(array_diff($mapped, $scripts));
	$unexpected = array_values(array_diff($scripts, $mapped, $non_commands));

	expect($missing)->toBe([], 'Every mapped command must name an existing cli/*.php script.')
		->and($unexpected)->toBe([], 'Classify new non-command files in $non_commands, or add commands to LegacyCommandMap.')
		->and(array_unique(array_values(LegacyCommandMap::commands())))
		->toHaveCount(count($mapped));
});

it('lists commands without bootstrapping the database', function (): void {
	$run   = console_run(CactiApplication::create(dirname(__DIR__, 4)), ['list', '--raw']);
	$names = array_map(static fn (string $line): string => strstr($line, ' ', true), explode("\n", trim($run->output)));

	expect($run->status)->toBe(0)
		->and($names)->toContain('device:add', 'database:audit', 'poller:reindex', 'rrd:splice', 'help', 'list')
		->and($names)->not->toContain('rrd:resize')
		->and($names)->toHaveCount(count(LegacyCommandMap::commands()) + 2);
});

it('runs every script under its command name and its script name', function (): void {
	$root        = dirname(__DIR__, 4);
	$application = CactiApplication::create($root);

	foreach (LegacyCommandMap::commands() as $script => $name) {
		$command = $application->find($name);

		expect($command)->toBeInstanceOf(LegacyScriptCommand::class)
			->and($application->find($script))->toBe($command)
			->and($command->aliases())->toBe([$script]);
	}
});

it('reads its version from include/cacti_version', function (): void {
	$root = dirname(__DIR__, 4);

	expect(CactiApplication::create($root)->version())->toBe(trim((string) file_get_contents($root . '/include/cacti_version')))
		->and(CactiApplication::create($root)->name())->toBe('Cacti')
		->and(console_run(CactiApplication::create($root), ['--version'])->output)->toBe('Cacti ' . trim((string) file_get_contents($root . '/include/cacti_version')) . "\n");
});

it('reports an unknown version when the version file is unavailable', function (): void {
	expect(CactiApplication::create('/path/that/does/not/exist')->version())->toBe('unknown');
});

it('reports an unknown command as an error without running anything', function (): void {
	$run = console_run(CactiApplication::create(dirname(__DIR__, 4)), ['not:a:command']);

	expect($run->status)->toBe(1)
		->and($run->errors)->toStartWith("ERROR: unknown command 'not:a:command'");
});

it('runs bin/cacti as a program', function (): void {
	$root    = dirname(__DIR__, 4);
	$process = proc_open([PHP_BINARY, $root . '/bin/cacti', '--version'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	$status  = proc_close($process);

	expect($status)->toBe(0)
		->and($output)->toBe('Cacti ' . trim((string) file_get_contents($root . '/include/cacti_version')) . "\n");
});

it('keeps raw argv and routes the launcher streams in descriptor order', function (): void {
	$argv   = ['cacti', '--version'];
	$input  = console_file('unused');
	$output = console_file();
	$errors = console_file();
	$root   = dirname(__DIR__, 4);

	expect(\Cacti\Console\Input\RawArgvInput::arguments([]))->toBe([])
		->and(\Cacti\Console\Input\RawArgvInput::arguments(['argv' => [3 => 'cacti', 5 => '--version']]))->toBe($argv)
		->and(CactiApplication::launch($root, $argv, $input, $output, $errors))->toBe(0)
		->and(console_read($output))->toBe('Cacti ' . trim((string) file_get_contents($root . '/include/cacti_version')) . "\n")
		->and(console_read($input))->toBe('unused')
		->and(console_read($errors))->toBe('');
});
