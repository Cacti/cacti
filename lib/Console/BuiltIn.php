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
enum BuiltIn: string {
	/** "completion [SHELL]" */
	case Completion = 'completion';

	/** "help [--format=FORMAT] [COMMAND]" */
	case Help = 'help';

	/** "list [--raw] [--format=FORMAT] [PREFIX]" */
	case List = 'list';

	public function spec(): CommandSpec {
		return match ($this) {
			self::Completion => new CommandSpec('completion', Text::__('Dump the shell completion script.'), parameters: [
				new Positional('shell', Text::__('The shell type (bash, zsh or fish).'), required: false),
			]),
			self::Help => new CommandSpec('help', Text::__('Show the usage of a command, or of bin/cacti itself.'), parameters: [
				new Setting('format', Text::__('Output format: txt or json.'), 'FORMAT', 'txt'),
				new Positional('command', Text::__('The command to describe.'), required: false),
			]),
			self::List => new CommandSpec('list', Text::__('List the commands.'), parameters: [
				new Flag('raw', Text::__('Write only the names, one to a line.')),
				new Setting('format', Text::__('Output format: txt or json.'), 'FORMAT', 'txt'),
				new Positional('prefix', Text::__('Show only the commands whose name starts with this.'), required: false),
			]),
		};
	}
}
