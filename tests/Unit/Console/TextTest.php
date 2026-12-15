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
});
