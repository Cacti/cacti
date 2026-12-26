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
use Cacti\Console\Testing\ConsoleTester;

function behaviour_questions_tester(): ConsoleTester {
	return ConsoleTester::of(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('device:remove', 'Remove a device.');
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			$poller = $out->choose('Poller', ['main', 'remote'], 'main');

			if (!$out->confirm('Remove router-1 from ' . $poller . '?', false)) {
				$out->result('kept');

				return 1;
			}

			$out->result('removed from ' . $poller);

			return 0;
		}
	});
}

it('asks on a terminal and acts on the answers', function (): void {
	// Given a command that asks which poller and then for confirmation
	// When someone at a terminal answers 2 and yes
	$run = behaviour_questions_tester()->run(['device:remove'], ['2', 'yes']);

	// Then the choices and questions appear on standard error and the answers are used
	expect($run->status)->toBe(0)
		->and($run->output)->toBe("removed from remote\n")
		->and($run->errors)->toBe("  1) main\n  2) remote\nPoller [main]: Remove router-1 from remote? [y/N]: ");
});

it('takes the safe defaults without asking under cron or when told not to ask', function (bool $interactive, ?array $answers): void {
	// Given the same command
	// When nobody can answer
	$run = behaviour_questions_tester()->run(['device:remove'], $answers, interactive: $interactive);

	// Then nothing is asked and the default "no" keeps the device
	expect($run->status)->toBe(1)
		->and($run->output)->toBe("kept\n")
		->and($run->errors)->toBe('');
})->with([
	'no terminal'     => [true, null],
	'non-interactive' => [false, ['yes']],
]);

it('asks again after an answer it cannot read', function (): void {
	// Given the same command
	// When the first confirmation answer is neither yes nor no
	$run = behaviour_questions_tester()->run(['device:remove'], ['', 'perhaps', 'y']);

	// Then the question is put again
	expect($run->output)->toBe("removed from main\n")
		->and($run->errors)->toContain("Please answer yes or no.\n");
});
