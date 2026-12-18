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

use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native command wrapper for cli/float_rrdfiles.php (rrd:float-files).
 */
final class FloatRrdfilesCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti RRDfile Data Float Tool, Version %s %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:float-files',
			Text::__('Float RRDfile data gaps across a time range using parallel workers.'),
			'float_rrdfiles',
			[
				new Setting('start', Text::__('Start timestamp or datetime.'), 'TIME', ''),
				new Setting('end', Text::__('End timestamp or datetime.'), 'TIME', ''),
				new Setting('type', Text::__('Process role: rmaster or child.'), 'TYPE', ''),
				new Setting('threads', Text::__('Number of parallel threads.'), 'N', ''),
				new Setting('child', Text::__('Child thread index.'), 'N', ''),
				new Setting('host-id', Text::__('Filter by host ID.'), 'ID', ''),
				new Setting('host-template_id', Text::__('Filter by host template ID.'), 'ID', ''),
				new Setting('graph-template-id', Text::__('Filter by graph template ID.'), 'ID', ''),
				new Setting('graph-ids', Text::__('Comma-separated local graph IDs.'), 'IDS', ''),
				new Setting('step', Text::__('Optional RRD step value.'), 'SEC', ''),
				new Flag('force', Text::__('Force execution.')),
				new Flag('resume', Text::__('Resume previous float operation.')),
				CommandOptions::debugOutput(),
			]
		);
	}
}
