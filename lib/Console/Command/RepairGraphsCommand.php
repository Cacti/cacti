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
 * Native command wrapper for cli/repair_graphs.php (graph:repair).
 */
final class RepairGraphsCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Graph Repair Tool, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph:repair',
			Text::__('Repair graph to data source relationships.'),
			'repair_graphs',
			[
				new Setting('host-id', Text::__('Host ID to repair (empty for all hosts).'), 'ID', ''),
				new Setting('data-template-id', Text::__('Data template ID to repair.'), 'ID', ''),
				new Setting('graph-template-id', Text::__('Graph template ID to repair.'), 'ID', ''),
				new Flag('show-sql', Text::__('Show SQL statements for the repair.')),
				new Flag('execute', Text::__('Perform the repair.')),
			]
		);
	}
}
