<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\Input\Invocation;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native command wrapper for cli/add_device.php (device:add).
 */
final class AddDeviceCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Device Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'device:add',
			Text::__('Add a new device to Cacti.'),
			'add_device',
			[
				...DeviceOptions::settings(),
				new Setting('format', Text::__('Output format.'), 'FMT', ''),
				new Flag('proxy', Text::__('Allow duplicate IP address.')),
				new Flag('list-host-templates', Text::__('List available device templates.')),
				new Flag('list-communities', Text::__('List known SNMP communities.')),
				new Flag('quiet', Text::__('List only the values, without headings.')),
				new Flag('result-only', Text::__('As --quiet, and print only the result when adding.'), ['q']),
				new Flag('verbose', Text::__('Also print the settings the device is added with.')),
				CommandOptions::debugOutput(),
			],
			// add_device.php --version=N sets the SNMP version
			'snmp-version'
		);
	}

	#[\Override]
	protected function arguments(Invocation $in): array {
		return array_map(
			static function (string $arg): string {
				if ($arg === '--debug') {
					return '-d';
				}

				// the script has only the short spelling
				if ($arg === '--result-only') {
					return '-q';
				}

				return str_starts_with($arg, '--snmp-version=') ? '--version=' . substr($arg, 15) : $arg;
			},
			InvocationArgv::toArgv($in)
		);
	}
}
