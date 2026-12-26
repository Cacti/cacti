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

use Cacti\Console\Output\CommandConsole;
use Cacti\Console\ScriptArgs;
use Cacti\Console\Verbosity;

mutates(Verbosity::class, ScriptArgs::class);

describe('Verbosity', function (): void {
	it('has the values of the POLLER_VERBOSITY constants', function (): void {
		expect([Verbosity::None->value, Verbosity::Low->value, Verbosity::Medium->value, Verbosity::High->value, Verbosity::Debug->value])
			->toBe([POLLER_VERBOSITY_NONE, POLLER_VERBOSITY_LOW, POLLER_VERBOSITY_MEDIUM, POLLER_VERBOSITY_HIGH, POLLER_VERBOSITY_DEBUG]);
	});

	it('steps up one level for each -v, from Low to at most Debug', function (int $count, Verbosity $level): void {
		expect(Verbosity::fromCount($count))->toBe($level);
	})->with([[-1, Verbosity::Low], [0, Verbosity::Low], [1, Verbosity::Medium], [2, Verbosity::High], [3, Verbosity::Debug], [4, Verbosity::Debug]]);

	it('shows a message meant for its own level or a lower one', function (): void {
		expect(Verbosity::Medium->shows(Verbosity::Low))->toBeTrue()
			->and(Verbosity::Medium->shows(Verbosity::Medium))->toBeTrue()
			->and(Verbosity::Medium->shows(Verbosity::High))->toBeFalse()
			->and(Verbosity::None->shows(Verbosity::None))->toBeTrue()
			->and(Verbosity::None->shows(Verbosity::Low))->toBeFalse();
	});
});

describe('ScriptArgs', function (): void {
	it('counts --verbose as one step and -vv, -vvv and longer runs by their v\'s', function (string $argument, int $steps): void {
		expect(ScriptArgs::verbosity($argument))->toBe($steps);
	})->with([
		['--verbose', 1], ['-vv', 2], ['-vvv', 3], ['-vvvv', 4],
		['-v', 0], ['--verbose=2', 0], ['-vv=1', 0], ['-vx', 0], ['-vvq', 0], ['x-vv', 0], ['-vv' . "\n", 0], ['--verbosee', 0], ['', 0],
	]);

	it('writes script lines through the output layer, in order with print', function (): void {
		ob_start();
		print 'before' . PHP_EOL;
		ScriptArgs::console(false, 0)->line('console');
		print 'after' . PHP_EOL;

		expect(ob_get_clean())->toBe('before' . PHP_EOL . 'console' . "\n" . 'after' . PHP_EOL);
	});

	it('maps -q to None and the verbose steps from Low, without colour, with the script\'s line end', function (): void {
		$quiet = ScriptArgs::console(true, 3);
		$loud  = ScriptArgs::console(false, 2, "\r\n");

		ob_start();
		$loud->table(['A'], [['1']]);
		$loud->notice('detail');
		$table = ob_get_clean();

		expect($quiet->verbosity())->toBe(Verbosity::None)
			->and($loud->verbosity())->toBe(Verbosity::High)
			->and(ScriptArgs::console(false, 0)->verbosity())->toBe(Verbosity::Low)
			->and($quiet->isInteractive())->toBeFalse()
			->and($table)->toBe("A\r\n-\r\n1\r\nNOTE: detail\r\n")
			->and($loud)->toBeInstanceOf(CommandConsole::class);
	});
});
