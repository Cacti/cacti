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

use Cacti\Console\Command\LegacyScriptCommand;
use Cacti\Console\Signal\PcntlSignalTrap;

/**
 * Builds the application bin/cacti runs: a LegacyScriptCommand for each cli/
 * script, registered by its command name from LegacyCommandMap and by its
 * script basename.
 */
final class CactiApplication {
	/**
	 * @param list<string> $argv
	 * @param resource     $stdin
	 * @param resource     $stdout
	 * @param resource     $stderr
	 */
	public static function launch(string $root, array $argv, mixed $stdin, mixed $stdout, mixed $stderr): int {
		return self::create($root)->run($argv, $stdin, $stdout, $stderr);
	}

	public static function create(string $root): ScriptApplication {
		$version     = @file_get_contents($root . '/include/cacti_version');
		$application = new ScriptApplication('Cacti', $version === false ? 'unknown' : trim($version), PcntlSignalTrap::whenAvailable());

		foreach (LegacyCommandMap::commands() as $script => $command) {
			$application->add(new LegacyScriptCommand($command, $script, $root));
		}

		return $application;
	}
}
