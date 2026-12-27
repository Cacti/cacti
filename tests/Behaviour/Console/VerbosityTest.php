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

function behaviour_verbosity_tester(): ConsoleTester {
	return ConsoleTester::of(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('report', 'Report.');
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			$out->result('result');
			$out->line('statistics');
			$out->notice('detail');
			$out->line('major step', Verbosity::High);
			$out->line('program flow', Verbosity::Debug);
			$out->fail('problem');

			return 0;
		}
	});
}

it('writes the result and the usual lines by default, and problems to standard error', function (): void {
	// Given a command that writes at every level
	// When it runs at the default verbosity
	$run = behaviour_verbosity_tester()->run(['report']);

	// Then the LOW lines and the result are written, and the error goes to stderr
	expect($run->output)->toBe("result\nstatistics\n")
		->and($run->errors)->toBe("ERROR: problem\n");
});

it('follows the levels of Cacti\'s log verbosity, one step at a time', function (Verbosity $verbosity, string $output): void {
	// Given the same command
	// When it runs at a higher verbosity each time
	$run = behaviour_verbosity_tester()->run(['report'], verbosity: $verbosity);

	// Then each step adds the next level: MEDIUM, HIGH, DEBUG
	expect($run->output)->toBe($output);
})->with([
	'medium' => [Verbosity::Medium, "result\nstatistics\nNOTE: detail\n"],
	'high'   => [Verbosity::High, "result\nstatistics\nNOTE: detail\nmajor step\n"],
	'debug'  => [Verbosity::Debug, "result\nstatistics\nNOTE: detail\nmajor step\nprogram flow\n"],
]);

it('writes only the result and errors when quiet', function (): void {
	// Given the same command
	// When it runs quietly
	$run = behaviour_verbosity_tester()->run(['report'], verbosity: Verbosity::None);

	// Then only the result and the error are written
	expect($run->output)->toBe("result\n")
		->and($run->errors)->toBe("ERROR: problem\n");
});
