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

use Cacti\Console\Output\Table;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Option;
use Cacti\Console\Spec\PositionalList;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;

/**
 * Help text in the layout of the cli/ scripts' own display_help():
 *
 *     usage: cacti poller:run [--force] [--poller=ID] [DEVICE...]
 *
 *     Run one polling cycle.
 *
 *     Optional:
 *         -h, --help       Show this help.
 *         -f, --force      Run even if the last cycle has not finished.
 *         -p, --poller=ID  Poll as this poller. (default: 1)
 *         DEVICE           Poll only this device.
 */
final class Help {
	/**
	 * The "usage:" lines of a command.
	 *
	 * @return list<string>
	 */
	public static function usage(string $program, CommandSpec $spec): array {
		$lines = [];

		foreach ($spec->usage !== [] ? $spec->usage : [self::synopsis($spec)] as $number => $usage) {
			$lines[] = rtrim(($number === 0 ? 'usage: ' : '       ') . $program . ' ' . $spec->name . ' ' . $usage);
		}

		return $lines;
	}

	/**
	 * The whole help of a command: usage, summary, then the "Required:" and
	 * "Optional:" blocks the cli/ scripts use.
	 *
	 * @return list<string>
	 */
	public static function command(string $program, CommandSpec $spec): array {
		$required = [];

		foreach ($spec->positionals() as $positional) {
			if ($positional->required) {
				$required[strtoupper($positional->name)] = $positional->summary;
			}
		}

		$lines = [...self::usage($program, $spec), '', $spec->summary, ''];

		if ($required !== []) {
			$lines = [...$lines, Text::__('Required:'), ...self::rows($required)];
		}

		return [...$lines, ...self::options($spec)];
	}

	/**
	 * The "Optional:" block: -h, --help, the options, then the optional arguments.
	 *
	 * @return list<string>
	 */
	public static function options(CommandSpec $spec): array {
		$rows = ['-h, --help' => Text::__('Show this help.')];

		foreach ($spec->parameters as $parameter) {
			if ($parameter instanceof Option) {
				$rows[self::label($parameter)] = self::describe($parameter);
			}
		}

		foreach ($spec->positionals() as $positional) {
			if (!$positional->required) {
				$rows[strtoupper($positional->name)] = $positional->summary;
			}
		}

		return [Text::__('Optional:'), ...self::rows($rows)];
	}

	/**
	 * A one-line synopsis derived from the parameters, after the command name.
	 */
	public static function synopsis(CommandSpec $spec): string {
		$parts = [];

		foreach ($spec->parameters as $parameter) {
			if ($parameter instanceof Option) {
				$parts[] = '[' . self::long($parameter) . ($parameter instanceof RepeatableSetting ? ' ...' : '') . ']';
			}
		}

		foreach ($spec->positionals() as $positional) {
			$word    = strtoupper($positional->name) . ($positional instanceof PositionalList ? '...' : '');
			$parts[] = $positional->required ? $word : '[' . $word . ']';
		}

		return implode(' ', $parts);
	}

	/**
	 * Labels and their descriptions, indented and aligned.
	 *
	 * @param array<string, string> $rows
	 *
	 * @return list<string>
	 */
	public static function rows(array $rows): array {
		$table = [];

		foreach ($rows as $label => $text) {
			$table[] = [$label, $text];
		}

		return array_map(static fn (string $line): string => '    ' . $line, Table::render([], $table));
	}

	private static function label(Option $option): string {
		return implode(', ', [...array_map(static fn (string $short): string => '-' . $short, $option->shortNames()), self::long($option)]);
	}

	/**
	 * "--force", or "--poller=ID" for an option with a value.
	 */
	private static function long(Option $option): string {
		$placeholder = $option instanceof Setting || $option instanceof RepeatableSetting ? '=' . $option->placeholder : '';

		return '--' . $option->name() . $placeholder;
	}

	private static function describe(Option $option): string {
		$text = $option->summary();

		if ($option->defaultValue() !== null) {
			$text = trim($text . ' ' . Text::__('(default: %s)', $option->defaultValue()));
		}

		if ($option instanceof RepeatableSetting) {
			$text = trim($text . ' ' . Text::__('(may be repeated)'));
		}

		return $text;
	}
}
