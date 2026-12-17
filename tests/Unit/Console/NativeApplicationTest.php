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

use Cacti\Console\NativeApplication;
use Cacti\Console\Command\Command;
use Cacti\Console\LegacyCommandMap;
use Cacti\Console\Testing\ConsoleTester;

mutates(NativeApplication::class);

it('registers every executable legacy CLI script exactly once', function (): void {
	$root         = dirname(__DIR__, 3);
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
	$run   = (new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3))))->run(['list', '--raw']);
	$names = explode("\n", trim($run->output));

	expect($run->status)->toBe(0)
		->and($names)->toContain('device:add', 'database:audit', 'poller:reindex', 'rrd:resize', 'completion', 'help', 'list')
		->and($names)->toHaveCount(count(LegacyCommandMap::commands()) + 3);
});

it('registers each migrated command and keeps both queue scripts available', function (): void {
	$root        = dirname(__DIR__, 3);
	$application = NativeApplication::create($root);

	foreach (LegacyCommandMap::commands() as $script => $name) {
		$command = $application->find($name);

		// Standalone CLI parsers remain available through the script dispatcher.
		if (in_array($script, ['health', 'queue_admin', 'queue_worker'], true)) {
			expect($command)->toBeInstanceOf(\Cacti\Console\Command\CapturedScriptCommand::class)
				->and($application->find($script))->toBe($command)
				->and($command->aliases())->toBe([$script]);

			continue;
		}

		expect($command)->toBeInstanceOf(Command::class)
			->and($application->find($script))->toBe($command)
			->and($command->spec()->aliases)->toBe([$script]);
	}
});

it('reads its version from include/cacti_version', function (): void {
	$root = dirname(__DIR__, 3);

	expect(NativeApplication::create($root)->version())->toBe(trim((string) file_get_contents($root . '/include/cacti_version')))
		->and(NativeApplication::create($root)->name())->toBe('Cacti')
		->and((new ConsoleTester(NativeApplication::create($root)))->run(['--version'])->output)->toBe('Cacti ' . trim((string) file_get_contents($root . '/include/cacti_version')) . "\n");
});

it('reports an unknown version when the version file is unavailable', function (): void {
	expect(NativeApplication::create('/path/that/does/not/exist')->version())->toBe('unknown');
});

it('reports an unknown command as an error without running anything', function (): void {
	$run = (new ConsoleTester(NativeApplication::create(dirname(__DIR__, 3))))->run(['not:a:command']);

	expect($run->status)->toBe(1)
		->and($run->errors)->toStartWith("ERROR: unknown command 'not:a:command'");
});

it('runs bin/cacti as a program', function (): void {
	$root    = dirname(__DIR__, 3);
	$process = proc_open([PHP_BINARY, $root . '/bin/cacti', '--version'], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
	$output  = stream_get_contents($pipes[1]);
	stream_get_contents($pipes[2]);
	$status  = proc_close($process);

	expect($status)->toBe(0)
		->and($output)->toBe('Cacti ' . trim((string) file_get_contents($root . '/include/cacti_version')) . "\n");
});

test('TTY handoff requires stderr to remain attached to the terminal', function () : void {
	$legacy  = file_get_contents(dirname(__DIR__, 3) . '/lib/Console/Command/CapturedScriptCommand.php');
	$console = file_get_contents(dirname(__DIR__, 3) . '/lib/Console/Output/Console.php');

	expect($legacy)->not->toBeFalse()
		->and($legacy)->toContain('$out->ownsTerminal()')
		->and($console)->toContain('return $this->isInteractive() && $this->out->isTerminal() && $this->err->isTerminal();');
});

it('keeps raw launcher streams separate when running native commands', function (): void {
	$input  = tmpfile();
	$output = tmpfile();
	$errors = tmpfile();
	$root   = dirname(__DIR__, 3);

	expect(NativeApplication::launch($root, ['cacti', '--version'], $input, $output, $errors))->toBe(0)
		->and(stream_get_contents($output, -1, 0))->toBe('Cacti ' . trim((string) file_get_contents($root . '/include/cacti_version')) . "\n")
		->and(stream_get_contents($input, -1, 0))->toBe('')
		->and(stream_get_contents($errors, -1, 0))->toBe('');
});
