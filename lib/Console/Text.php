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
 * Message translation and terminal-safe text for the console component.
 *
 * bin/cacti lists and dispatches commands before any Cacti bootstrap, so the
 * gettext layer in include/global_languages.php is not always loaded. Text::__()
 * uses Cacti's __() when it exists and formats the message itself otherwise.
 * The method keeps the name __ so that locales/update-pot.sh extracts its
 * literal messages into the cacti domain.
 */
final class Text {
	/**
	 * Every C0 control except tab and line feed, a carriage return that does
	 * not end a CRLF pair, DEL and the C1 controls U+0080 to U+009F.
	 */
	private const string CONTROLS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{80}-\x{9F}]|\r(?!\n)/u';

	/** @var (\Closure(string, string|int|float...): ?string)|null */
	private static ?\Closure $translator = null;

	/**
	 * Replace the translator, or restore the default with null.
	 *
	 * A translator that returns null leaves the message to be formatted here.
	 *
	 * @param (\Closure(string, string|int|float...): ?string)|null $translator
	 */
	public static function setTranslator(?\Closure $translator): void {
		self::$translator = $translator;
	}

	/**
	 * Translate a message in the cacti domain and substitute its arguments.
	 */
	public static function __(string $message, string|int|float ...$args): string {
		$translated = (self::$translator ?? self::defaultTranslator())($message, ...$args);

		// like Cacti's __(), a message without arguments is not a format, so a '%' in it stays
		return $translated ?? ($args === [] ? $message : vsprintf($message, $args));
	}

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

	/**
	 * The number of terminal columns a string occupies once cleaned.
	 */
	public static function width(string $text): int {
		return mb_strwidth(self::clean($text), 'UTF-8');
	}

	/**
	 * @return \Closure(string, string|int|float...): ?string
	 */
	private static function defaultTranslator(): \Closure {
		return static fn (string $message, string|int|float ...$args): ?string => \function_exists('__') ? \__($message, ...$args) : null;
	}
}
