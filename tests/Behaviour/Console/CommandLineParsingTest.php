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

use Cacti\Console\Command\Command;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Testing\ConsoleTester;

function behaviour_parsing_tester(): ConsoleTester {
	return ConsoleTester::of(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('poller:run', 'Run one polling cycle.', parameters: [
				new Flag('force', 'Run even if the last cycle has not finished.', ['f']),
				new Setting('poller', 'Poll as this poller.', 'ID', '1', ['p']),
				new Positional('device', 'Only this device.', required: false),
			]);
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			$out->result(sprintf('force=%d poller=%s device=%s', (int) $in->flag('force'), $in->setting('poller'), $in->positional('device') ?? '-'));

			return 0;
		}
	});
}

it('reads options in any of the GNU forms, mixed with arguments', function (array $words): void {
	// Given a command with a flag, a setting and an argument
	$tester = behaviour_parsing_tester();

	// When it is run with the options spelled in different ways
	$run = $tester->run(['poller:run', ...$words]);

	// Then each spelling means the same
	expect($run->status)->toBe(0)
		->and($run->output)->toBe("force=1 poller=2 device=router\n");
})->with([
	[['--force', '--poller=2', 'router']],
	[['router', '-f', '--poller', '2']],
	[['-fp2', 'router']],
	[['-f', '-p', '2', 'router']],
	[['-p=2', '-f', 'router']],
]);

it('takes a word after -- as an argument even if it starts with a dash', function (): void {
	// Given the same command
	// When the device name starts with a dash
	$run = behaviour_parsing_tester()->run(['poller:run', '--', '-router']);

	// Then it reaches the command as the device
	expect($run->output)->toBe("force=0 poller=1 device=-router\n");
});

it('refuses an unknown option with the usage and status 1', function (): void {
	// Given the same command
	// When an option it does not have is given
	$run = behaviour_parsing_tester()->run(['poller:run', '--bogus']);

	// Then the error and the usage go to standard error and nothing runs
	expect($run->status)->toBe(1)
		->and($run->output)->toBe('')
		->and($run->errors)->toBe("ERROR: unrecognized option '--bogus'\nusage: cacti poller:run [--force] [--poller=ID] [DEVICE]\nTry 'cacti poller:run --help' for more information.\n");
});

it('shows the help instead of running for --help', function (): void {
	// Given the same command
	// When --help is given among other words
	$run = behaviour_parsing_tester()->run(['poller:run', '-f', '--help', '--bogus']);

	// Then the usage is shown and the command does not run
	expect($run->status)->toBe(0)
		->and($run->output)->toStartWith("usage: cacti poller:run [--force] [--poller=ID] [DEVICE]\n\nRun one polling cycle.\n")
		->and($run->output)->not->toContain('force=');
});
