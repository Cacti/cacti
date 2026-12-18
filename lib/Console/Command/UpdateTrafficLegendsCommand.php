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
 * Native command wrapper for cli/update_traffic_legends_max_peak.php
 * (graph-template:update-traffic-legends).
 */
final class UpdateTrafficLegendsCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Traffic Legend Max Peak Update Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph-template:update-traffic-legends',
			Text::__('Show Max average and Max peak on the stock interface traffic Graphs.'),
			'update_traffic_legends_max_peak',
			[
				new Flag('dry-run', Text::__('List changes without saving them (default).')),
				new Flag('apply', Text::__('Update matching Graph Templates and their existing Graphs.')),
				new Setting('batch-size', Text::__('Read 1 to 1000 Graph IDs at a time (default 100).'), 'N', ''),
			]
		);
	}
}
