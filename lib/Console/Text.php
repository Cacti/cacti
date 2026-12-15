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

namespace Cacti\Console;

/**
 * Terminal-safe text for the console component.
 */
final class Text {
	/**
	 * Every C0 control except tab and line feed, a carriage return that does
	 * not end a CRLF pair, DEL and the C1 controls U+0080 to U+009F.
	 */
	private const string CONTROLS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{80}-\x{9F}]|\r(?!\n)/u';

	/**
	 * Make text safe to show on a terminal.
	 *
	 * The controls a terminal would act on (moving the cursor, clearing the
	 * screen, retitling the window or starting an ECMA-48 sequence) become
	 * U+FFFD. Bytes that are not UTF-8, such as a lone 0x9B, become "?".
	 * Tabs, line feeds and Windows CRLF line ends are kept.
	 */
	public static function clean(string $text): string {
		// preg_replace() returns null only for a broken pattern; this one is constant and the subject is scrubbed
		return (string) preg_replace(self::CONTROLS, "\u{FFFD}", mb_scrub($text, 'UTF-8')); // @pest-mutate-ignore: RemoveStringCast
	}
}
