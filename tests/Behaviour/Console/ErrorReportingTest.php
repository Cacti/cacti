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
use Cacti\Console\Verbosity;

function behaviour_failing_tester(): ConsoleTester {
	return ConsoleTester::of(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('database:check', 'Check the database.');
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			$out->line('checking');

			throw new RuntimeException('Table poller_item is marked as crashed');
		}
	});
}

it('reports a failure as one ERROR line, as the cli scripts do, and exits with 1', function (): void {
	// Given a command that fails part way through
	// When it runs normally or quietly
	$normal = behaviour_failing_tester()->run(['database:check']);
	$quiet  = behaviour_failing_tester()->run(['database:check'], verbosity: Verbosity::None);

	// Then standard error holds just the ERROR line
	expect($normal->status)->toBe(1)
		->and($normal->output)->toBe("checking\n")
		->and($normal->errors)->toBe("ERROR: Table poller_item is marked as crashed\n")
		->and($quiet->errors)->toBe("ERROR: Table poller_item is marked as crashed\n");
});

it('adds the exception and its trace at debug verbosity', function (): void {
	// Given the same command
	// When it runs at debug verbosity
	$run = behaviour_failing_tester()->run(['database:check'], verbosity: Verbosity::Debug);

	// Then the class, where it was raised and the trace follow the ERROR line
	expect($run->errors)->toStartWith("ERROR: Table poller_item is marked as crashed\n  RuntimeException at " . __FILE__ . ':')
		->and($run->errors)->toContain("\n  #0 ");
});
