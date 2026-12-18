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
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Positional;
use Cacti\Console\Spec\Setting;

/**
 * The commands the application answers itself.
 */
enum ScriptBuiltIn: string {
	/** "help [--format=FORMAT] [COMMAND]" */
	case Help = 'help';

	/** "list [--raw] [--format=FORMAT] [NAMESPACE]" */
	case List = 'list';

	public function spec(): CommandSpec {
		$format = new Setting('format', 'Output format: txt or json.', 'FORMAT', 'txt');

		if ($this === self::Help) {
			return new CommandSpec('help', 'Show the usage of a command, or of bin/cacti itself.', automaticHelp: false, parameters: [
				...self::common(),
				new Flag('raw'),
				$format,
				new Positional('command', 'The command to describe.', required: false),
			]);
		}

		return new CommandSpec('list', 'List the commands.', automaticHelp: false, parameters: [
			...self::common(),
			new Flag('raw', 'Write only the names and descriptions.'),
			new Flag('short'),
			$format,
			new Positional('namespace', 'Show only the commands in this namespace, such as device.', required: false),
		]);
	}

	/**
	 * The options bin/cacti takes on either side of a built-in command.
	 *
	 * Those without a description change nothing. They are accepted because
	 * bin/cacti has always taken them, and cron jobs may pass them.
	 *
	 * @return list<Flag>
	 */
	public static function common(): array {
		return [
			new Flag('help', 'Show this help.', ['h']),
			new Flag('version', 'Show the version.', ['V']),
			new Flag('quiet', 'Write only errors.', ['q']),
			new Flag('silent', 'Write nothing.'),
			new Flag('no-interaction', short: ['n']),
			new Flag('verbose', short: ['v']),
			new Flag('ansi'),
			new Flag('no-ansi'),
		];
	}
}
