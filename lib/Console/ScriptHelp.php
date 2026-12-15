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

use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Option;
use Cacti\Console\Spec\Setting;

/**
 * Help text in the layout of the cli/ scripts' own display_help():
 *
 *     usage: cacti poller:run [--force] [--poller=ID] [DEVICE]
 *
 *     Run one polling cycle.
 *
 *     Optional:
 *         -f, --force  Run even if the last cycle has not finished.
 *         --poller=ID  Poll as this poller. (default: 1)
 *         DEVICE       Poll only this device.
 */
final class ScriptHelp {
	/**
	 * The "usage:" line of a command.
	 */
	public static function usage(string $program, CommandSpec $spec): string {
		return rtrim('usage: ' . $program . ' ' . $spec->name . ' ' . self::synopsis($spec));
	}

	/**
	 * The whole help of a command: usage, summary, then the "Optional:" block the cli/ scripts use.
	 *
	 * @return list<string>
	 */
	public static function command(string $program, CommandSpec $spec): array {
		return [self::usage($program, $spec), '', $spec->summary, '', ...self::options($spec)];
	}

	/**
	 * The "Optional:" block: the options, then the optional arguments.
	 * Without a command, show the common options of the application.
	 * An option without a description changes nothing and is left out.
	 *
	 * @return list<string>
	 */
	public static function options(?CommandSpec $spec = null): array {
		$rows = [];

		foreach ($spec->parameters ?? ScriptBuiltIn::common() as $parameter) {
			if ($parameter instanceof Option && $parameter->summary() !== '') {
				$rows[self::label($parameter)] = self::describe($parameter);
			}
		}

		foreach ($spec?->positionals() ?? [] as $positional) {
			$rows[strtoupper($positional->name)] = $positional->summary;
		}

		return ['Optional:', ...self::rows($rows)];
	}

	/**
	 * A one-line synopsis derived from the parameters, after the command name.
	 */
	public static function synopsis(CommandSpec $spec): string {
		$parts = [];

		foreach ($spec->parameters as $parameter) {
			if ($parameter instanceof Option && $parameter->summary() !== '') {
				$parts[] = '[' . self::long($parameter) . ']';
			}
		}

		foreach ($spec->positionals() as $positional) {
			$parts[] = '[' . strtoupper($positional->name) . ']';
		}

		return implode(' ', $parts);
	}

	/**
	 * Labels and their descriptions in two columns.
	 *
	 * @param array<string, string> $rows
	 *
	 * @return list<string>
	 */
	public static function rows(array $rows, string $indent = '    ', string $gap = '  '): array {
		if ($rows === []) {
			return [];
		}

		$width = max(array_map(strlen(...), array_keys($rows)));
		$lines = [];

		foreach ($rows as $label => $text) {
			$lines[] = rtrim($indent . str_pad($label, $width) . $gap . $text);
		}

		return $lines;
	}

	private static function label(Option $option): string {
		return implode(', ', [...array_map(static fn (string $short): string => '-' . $short, $option->shortNames()), self::long($option)]);
	}

	/**
	 * "--force", or "--poller=ID" for an option with a value.
	 */
	private static function long(Option $option): string {
		$placeholder = $option instanceof Setting ? '=' . $option->placeholder : '';

		return '--' . $option->name() . $placeholder;
	}

	private static function describe(Option $option): string {
		return $option->summary() . ($option->defaultValue() === null ? '' : sprintf(' (default: %s)', $option->defaultValue()));
	}
}
