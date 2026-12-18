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
use Cacti\Console\Text;

/**
 * Native command wrapper for cli/repair_database.php (database:repair).
 */
final class RepairDatabaseCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Database Repair Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'database:repair',
			Text::__('Repair Cacti database tables and restore orphaned records.'),
			'repair_database',
			[
				new Flag('tables', Text::__('Repair database tables.')),
				new Flag('force', Text::__('Force repair operations.')),
				new Flag('dynamic', Text::__('Convert tables to Dynamic row format.')),
				new Flag('local', Text::__('Run on local remote collector database.')),
				new Flag('form', Text::__('Use USE_FRM when repairing tables.')),
				CommandOptions::debugOutput(),
			]
		);
	}
}
