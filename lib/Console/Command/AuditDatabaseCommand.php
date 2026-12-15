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
 * Native command wrapper for cli/audit_database.php (database:audit).
 */
final class AuditDatabaseCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Database Audit Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'database:audit',
			Text::__('Audit Cacti database schema against canonical definitions.'),
			'audit_database',
			[
				new Flag('create', Text::__('Create audit schema baseline.')),
				new Flag('load', Text::__('Load audit schema metadata.')),
				new Flag('report', Text::__('Report schema differences.')),
				new Flag('upgrade', Text::__('Update database schema.')),
				new Flag('repair', Text::__('Repair schema discrepancies.')),
				new Flag('alters', Text::__('Output ALTER TABLE statements.')),
				new Flag('debug', Text::__('Enable debug output.'), ['D', 'd']),
			]
		);
	}
}
