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
 * Native command wrapper for cli/rrdresize.php (rrd:resize).
 */
final class RrdresizeCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti RRDfile Reassign Data Template, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:resize',
			Text::__('Resize RRDfiles and reassign Data Templates.'),
			'rrdresize',
			[
				new Setting('data-template-id', Text::__('Target Data Template ID.'), 'ID', ''),
				new Setting('backup', Text::__('Backup directory path.'), 'DIR', ''),
				new Flag('list-data-templates', Text::__('List known Data Templates.')),
				new Flag('dry-run', Text::__('Simulate changes without modifying files.')),
				CommandOptions::debugOutput(),
			]
		);
	}
}
