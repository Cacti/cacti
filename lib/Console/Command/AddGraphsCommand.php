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
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native command wrapper for cli/add_graphs.php (graph:add).
 */
final class AddGraphsCommand extends ScriptBackedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Graphs Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph:add',
			Text::__('Create Cacti graphs from graph templates or data queries.'),
			'add_graphs',
			[
				new Setting('host-id', Text::__('Target host ID.'), 'ID', ''),
				new Setting('graph-type', Text::__('Graph type: cg or ds.'), 'TYPE', ''),
				new Setting('graph-template-id', Text::__('Graph template ID.'), 'ID', ''),
				new Setting('graph-title', Text::__('Custom graph title.'), 'TITLE', ''),
				new Setting('host-template-id', Text::__('Filter host template ID.'), 'ID', ''),
				new Setting('input-fields', Text::__('Custom input fields string.'), 'FIELDS', ''),
				new Setting('snmp-query-id', Text::__('SNMP data query ID.'), 'ID', ''),
				new Setting('snmp-query-type-id', Text::__('SNMP query graph type ID.'), 'ID', ''),
				new Setting('reindex-method', Text::__('Reindex method: none, uptime, index, fields.'), 'METHOD', ''),
				new RepeatableSetting('snmp-field', Text::__('SNMP query field name.'), 'FIELD'),
				new RepeatableSetting('snmp-value', Text::__('SNMP query field value.'), 'VAL'),
				new RepeatableSetting('snmp-value-regex', Text::__('SNMP query field value regex.'), 'REGEX'),
				new RepeatableSetting('snmp-field-exclude', Text::__('SNMP query field name to exclude.'), 'FIELD'),
				new RepeatableSetting('snmp-value-exclude', Text::__('SNMP query value regex to exclude.'), 'REGEX'),
				CommandOptions::listHosts(),
				CommandOptions::listGraphTemplates(),
				new Flag('list-snmp-queries', Text::__('List existing SNMP queries.')),
				new Flag('list-query-types', Text::__('List SNMP query types.')),
				new Flag('list-snmp-fields', Text::__('List SNMP fields for a host.')),
				new Flag('list-snmp-values', Text::__('List SNMP values for a host field.')),
				new Flag('list-input-fields', Text::__('List input fields for a graph template.')),
				new Flag('force', Text::__('Force creating duplicate graphs.')),
				CommandOptions::quiet(),
			]
		);
	}
}
