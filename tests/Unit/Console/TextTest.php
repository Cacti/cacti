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

use Cacti\Console\Text;

mutates(Text::class);

afterEach(function (): void {
	Text::setTranslator(null);
});

describe('Text', function (): void {
	it('replaces the controls a terminal acts on with U+FFFD', function (string $input, string $shown): void {
		expect(Text::clean($input))->toBe($shown);
	})->with([
		'escape sequence'      => ["a\e[2Jb", "a\u{FFFD}[2Jb"],
		'bell and NUL'         => ["\x07x\x00", "\u{FFFD}x\u{FFFD}"],
		'first and last C0'    => ["\x01\x08\x0b\x0c\x0e\x1f", str_repeat("\u{FFFD}", 6)],
		'DEL'                  => ["\x7f", "\u{FFFD}"],
		'C1 controls'          => ["\u{80}\u{9B}\u{9F}", str_repeat("\u{FFFD}", 3)],
		'lone carriage return' => ["50%\r100%", "50%\u{FFFD}100%"],
		'CR at the end'        => ["line\r", "line\u{FFFD}"],
		'CR before CR LF'      => ["a\r\r\nb", "a\u{FFFD}\r\nb"],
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
