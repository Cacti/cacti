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
use Cacti\Console\Output\ColourMode;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Testing\ConsoleTester;

function behaviour_echo_tester(): ConsoleTester {
	return ConsoleTester::of(new class() implements Command {
		public function spec(): CommandSpec {
			return new CommandSpec('device:show', 'Show a device.', parameters: [new Positional('description')]);
		}

		public function handle(Invocation $in, CommandConsole $out): int {
			$out->line('Device: ' . $in->positional('description'));
			$out->table(['Description'], [[(string) $in->positional('description')]]);
			$out->fail('Device ' . $in->positional('description') . ' is down');

			return 0;
		}
	});
}

it('shows terminal controls in stored text as U+FFFD instead of acting on them', function (): void {
	// Given a device description holding a screen-clearing sequence and a bell
	$description = "core\e[2J\x07";

	// When a command prints it as a line, in a table and in an error
	$run = behaviour_echo_tester()->run(['device:show', $description], colour: ColourMode::Always);

	// Then no control character reaches the terminal, and only the console's own colours remain
	expect($run->output)->toBe("Device: core\u{FFFD}[2J\u{FFFD}\n\e[1mDescription\e[0m\n-----------\ncore\u{FFFD}[2J\u{FFFD}\n")
		->and($run->errors)->toBe("\e[1;31mERROR:\e[0m Device core\u{FFFD}[2J\u{FFFD} is down\n");
});

it('keeps Windows line ends in stored text', function (): void {
	// Given text that came from a Windows system with CRLF line ends
	// When a command prints it
	$run = behaviour_echo_tester()->run(['device:show', "first\r\nsecond"]);

	// Then the CRLF is kept, and only a carriage return on its own is replaced
	expect($run->output)->toStartWith("Device: first\r\nsecond\n");
});

it('reads markup-looking text as plain text', function (): void {
	// Given a description that looks like markup
	// When a command prints it
	$run = behaviour_echo_tester()->run(['device:show', '<error>x</error> <fg=red>y</>']);

	// Then it is printed exactly as stored
	expect($run->output)->toStartWith("Device: <error>x</error> <fg=red>y</>\n");
});
