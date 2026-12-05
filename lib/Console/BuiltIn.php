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

/**
 * The commands the application answers itself.
 */
enum BuiltIn: string {
	/** "help [COMMAND]" */
	case Help = 'help';

	/** "list [--raw] [PREFIX]" */
	case List = 'list';

	public function spec(): CommandSpec {
		return match ($this) {
			self::Help => new CommandSpec('help', Text::__('Show the usage of a command, or of bin/cacti itself.'), parameters: [
				new Positional('command', Text::__('The command to describe.'), required: false),
			]),
			self::List => new CommandSpec('list', Text::__('List the commands.'), parameters: [
				new Flag('raw', Text::__('Write only the names, one to a line.')),
				new Positional('prefix', Text::__('Show only the commands whose name starts with this.'), required: false),
			]),
		};
	}
}
