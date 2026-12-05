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

use Cacti\Console\Output\Console;
use Cacti\Console\ScriptArgs;
use Cacti\Console\Text;
use Cacti\Console\Verbosity;

mutates(Text::class, Verbosity::class, ScriptArgs::class);

afterEach(function (): void {
	Text::setTranslator(null);
});

describe('Text', function (): void {
	it('replaces the controls a terminal acts on with U+FFFD', function (string $input, string $shown): void {
		expect(Text::clean($input))->toBe($shown);
	})->with([
		'escape sequence'    => ["a\e[2Jb", "a\u{FFFD}[2Jb"],
		'bell and NUL'       => ["\x07x\x00", "\u{FFFD}x\u{FFFD}"],
		'first and last C0'  => ["\x01\x08\x0b\x0c\x0e\x1f", str_repeat("\u{FFFD}", 6)],
		'DEL'                => ["\x7f", "\u{FFFD}"],
		'C1 controls'        => ["\u{80}\u{9B}\u{9F}", str_repeat("\u{FFFD}", 3)],
		'lone carriage return' => ["50%\r100%", "50%\u{FFFD}100%"],
		'CR at the end'      => ["line\r", "line\u{FFFD}"],
		'CR before CR LF'    => ["a\r\r\nb", "a\u{FFFD}\r\nb"],
	]);

	it('keeps tabs, line feeds, Windows line ends and printable text', function (): void {
		expect(Text::clean("tab\there\nnext\r\nwin é \u{A0}\u{2603} ~"))->toBe("tab\there\nnext\r\nwin é \u{A0}\u{2603} ~");
	});

	it('turns bytes that are not UTF-8 into question marks', function (): void {
		expect(Text::clean("a\x9b31m\xffb"))->toBe('a?31m?b');
	});

	it('measures the cleaned width of text in terminal columns', function (): void {
		expect(Text::width('abc'))->toBe(3)
			->and(Text::width('日本'))->toBe(4)
			->and(Text::width("a\e"))->toBe(2);
	});

	it('translates through Cacti\'s __() when it is loaded', function (): void {
		expect(Text::__('%s of %d', 'one', 2))->toBe('one of 2')
			->and(Text::__('100% plain'))->toBe('100% plain')
			->and(Text::__('100%% done'))->toBe('100% done');
	});

	it('uses a translator that is set, and formats the message when it declines', function (): void {
		Text::setTranslator(static fn (string $message, string|int|float ...$args): ?string => $message === 'hello %s' ? 'bonjour ' . $args[0] : null);

		expect(Text::__('hello %s', 'Cacti'))->toBe('bonjour Cacti')
			->and(Text::__('%d items', 3))->toBe('3 items')
			->and(Text::__('50% done'))->toBe('50% done');
	});
});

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
			->and($loud)->toBeInstanceOf(Console::class);
	});
});
