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

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Text;

/**
 * Native replacement for cli/audit_graph_template_inputs.php (graph-template:audit-inputs).
 */
final class AuditGraphTemplateInputsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Graph Template Input Audit, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph-template:audit-inputs',
			Text::__('Audit graph template input integrity without changing database state.'),
			'audit_graph_template_inputs',
			[
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		$invalid_columns = [];

		$inputs = db_fetch_assoc('SELECT id, column_name FROM graph_template_input ORDER BY id');

		if (is_array($inputs)) {
			foreach ($inputs as $input) {
				if (!graph_template_input_column_is_allowed((string) $input['column_name'])) {
					$invalid_columns[] = (int) $input['id'];
				}
			}
		}

		$orphan_definitions = db_fetch_assoc('SELECT gtid.graph_template_input_id, gtid.graph_template_item_id
			FROM graph_template_input_defs AS gtid
			LEFT JOIN graph_template_input AS input
			ON input.id = gtid.graph_template_input_id
			LEFT JOIN graph_templates_item AS item
			ON item.id = gtid.graph_template_item_id
			WHERE input.id IS NULL OR item.id IS NULL');

		$cross_template_definitions = db_fetch_assoc('SELECT gtid.graph_template_input_id, gtid.graph_template_item_id
			FROM graph_template_input_defs AS gtid
			INNER JOIN graph_template_input AS input
			ON input.id = gtid.graph_template_input_id
			INNER JOIN graph_templates_item AS item
			ON item.id = gtid.graph_template_item_id
			WHERE input.graph_template_id <> item.graph_template_id');

		$non_template_definitions = db_fetch_assoc('SELECT gtid.graph_template_input_id, gtid.graph_template_item_id
			FROM graph_template_input_defs AS gtid
			INNER JOIN graph_templates_item AS item
			ON item.id = gtid.graph_template_item_id
			WHERE item.local_graph_id <> 0');

		$empty_inputs = db_fetch_assoc('SELECT input.id
			FROM graph_template_input AS input
			LEFT JOIN graph_template_input_defs AS gtid
			ON gtid.graph_template_input_id = input.id
			WHERE gtid.graph_template_input_id IS NULL');

		$findings = [
			'disallowed column names'         => $invalid_columns,
			'orphaned definitions'            => $orphan_definitions,
			'cross-template definitions'      => $cross_template_definitions,
			'non-template item definitions'   => $non_template_definitions,
			'inputs without associated items' => $empty_inputs,
		];

		$finding_count = 0;

		foreach ($findings as $label => $rows) {
			$count = cacti_sizeof($rows);
			$finding_count += $count;
			$out->line(sprintf('%-32s %d', $label . ':', $count));
		}

		if ($finding_count > 0) {
			$out->warn('Graph template input integrity findings detected; no changes were made.');

			return 2;
		}

		$out->result('Graph template input integrity audit passed.');

		return 0;
	}
}
