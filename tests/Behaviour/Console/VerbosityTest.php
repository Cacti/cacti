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
use Cacti\Console\Output\Console;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Testing\ConsoleTester;
use Cacti\Console\Verbosity;

function behaviour_verbosity_tester(): ConsoleTester {
	return ConsoleTester::of(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('report', 'Report.');
		}

		public function handle(Invocation $in, Console $out): int {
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
	// When it runs without -q or -v
	$run = behaviour_verbosity_tester()->run(['report']);

	// Then the LOW lines and the result are written, and the error goes to stderr
	expect($run->output)->toBe("result\nstatistics\n")
		->and($run->errors)->toBe("ERROR: problem\n");
});

it('follows the levels of Cacti\'s log verbosity, one step for each -v', function (array $flags, string $output): void {
	// Given the same command
	// When it runs with more -v each time
	$run = behaviour_verbosity_tester()->run([...$flags, 'report']);

	// Then each step adds the next level: MEDIUM, HIGH, DEBUG
	expect($run->output)->toBe($output);
})->with([
	'-v'   => [['-v'], "result\nstatistics\nNOTE: detail\n"],
	'-vv'  => [['-vv'], "result\nstatistics\nNOTE: detail\nmajor step\n"],
	'-vvv' => [['-vvv'], "result\nstatistics\nNOTE: detail\nmajor step\nprogram flow\n"],
]);

it('writes only the result and errors with -q', function (): void {
	// Given the same command
	// When it runs with -q
	$run = behaviour_verbosity_tester()->run(['-q', 'report']);

	// Then only the result and the error are written
	expect($run->output)->toBe("result\n")
		->and($run->errors)->toBe("ERROR: problem\n");
});
