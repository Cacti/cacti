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

use Cacti\Console\Signal\PcntlSignalTrap;
use Cacti\Console\Testing\ConsoleTester;

/**
 * The cli/ scripts that run a native command, by script basename.
 *
 * Each of these scripts hands its arguments to the command through
 * CommandRunner; the other scripts in LegacyCommandMap parse their own.
 *
 * @return array<string, class-string<Cacti\Console\Command\Command>>
 */
function native_command_classes(): array {
	return [
		'add_group'                         => Cacti\Console\Command\AddGroupCommand::class,
		'add_group_perms'                   => Cacti\Console\Command\AddGroupPermsCommand::class,
		'add_perms'                         => Cacti\Console\Command\AddPermsCommand::class,
		'add_site'                          => Cacti\Console\Command\AddSiteCommand::class,
		'add_tree'                          => Cacti\Console\Command\AddTreeCommand::class,
		'change_device'                     => Cacti\Console\Command\ChangeDeviceCommand::class,
		'copy_user'                         => Cacti\Console\Command\CopyUserCommand::class,
		'host_update_template'              => Cacti\Console\Command\HostUpdateTemplateCommand::class,
		'remove_device'                     => Cacti\Console\Command\RemoveDeviceCommand::class,
		'show_perms'                        => Cacti\Console\Command\ShowPermsCommand::class,
	];
}

/**
 * A tester holding every native command, found by name or script basename,
 * with the signal trap CommandRunner::launch() gives a script.
 */
function native_console_tester(string $root): ConsoleTester {
	$tester = new ConsoleTester(PcntlSignalTrap::whenAvailable());

	foreach (native_command_classes() as $class) {
		$tester->add(new $class($root));
	}

	return $tester;
}
