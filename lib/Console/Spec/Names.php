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

namespace Cacti\Console\Spec;

use Cacti\Console\Exception\SpecError;

/**
 * The naming rules every parameter and command follows.
 */
final class Names {
	/**
	 * A parameter name: letters, digits, '-' and '_', not starting with '-' or '_'.
	 */
	public static function parameter(string $name): string {
		if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/D', $name) !== 1) {
			throw new SpecError(sprintf('"%s" is not a valid parameter name.', $name));
		}

		return $name;
	}

	/**
	 * One-character option names: any single character except '-', '=' and white space.
	 *
	 * @param  list<string> $names
	 * @return list<string>
	 */
	public static function short(array $names): array {
		foreach ($names as $name) {
			if (preg_match('/^[^\s=-]$/Du', $name) !== 1) {
				throw new SpecError(sprintf('"%s" is not a valid one-character option name.', $name));
			}
		}

		return $names;
	}

	/**
	 * A command name: words of lower-case letters, digits, '-' and '_', joined by ':'.
	 */
	public static function command(string $name): string {
		if (preg_match('/^[a-z0-9][a-z0-9_-]*(?::[a-z0-9][a-z0-9_-]*)*$/D', $name) !== 1) {
			throw new SpecError(sprintf('"%s" is not a valid command name.', $name));
		}

		return $name;
	}
}
