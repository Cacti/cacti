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
use Cacti\Console\Spec\Flag;
use Cacti\Console\Text;

/**
 * Native replacement for cli/repair_templates.php (template:repair).
 */
final class RepairTemplatesCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Database Template Repair Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'template:repair',
			Text::__('Check or repair damaged Data and Graph Templates missing hashes.'),
			'repair_templates',
			[
				new Flag('execute', Text::__('Perform the repair instead of checking only.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$execute = $in->flag('execute');

		$out->line($execute ? 'NOTE: Repairing All Duplicated Templates' : 'NOTE: Performing Check of Templates');
		$out->line($execute ? 'NOTE: Repairing Data Templates' : 'NOTE: Performing Check of Data Templates');

		$damagedDataIds = db_fetch_assoc("SELECT DISTINCT data_template_id FROM data_template_rrd WHERE hash='' AND local_data_id=0");

		if (is_array($damagedDataIds) && cacti_sizeof($damagedDataIds) > 0) {
			foreach ($damagedDataIds as $id) {
				$name = (string) db_fetch_cell_prepared('SELECT name FROM data_template WHERE id = ?', [$id['data_template_id']]);
				$out->line("NOTE: Data Template '$name' is Damaged and can be repaired");
			}

			$damagedData = db_fetch_assoc("SELECT * FROM data_template_rrd WHERE hash='' AND local_data_id=0");

			if (is_array($damagedData) && cacti_sizeof($damagedData) > 0) {
				$out->line("NOTE: -- Damaged Data Templates Objects Found is '" . cacti_sizeof($damagedData) . "'");

				if ($execute) {
					foreach ($damagedData as $template) {
						$hash = get_hash_data_template((int) $template['local_data_template_rrd_id'], 'data_template_item');
						db_execute_prepared('UPDATE data_template_rrd SET hash = ? WHERE id = ?', [$hash, $template['id']]);
					}
				}
			}
		} else {
			$out->line('NOTE: No Damaged Data Templates Found');
		}

		$out->line($execute ? 'NOTE: Repairing Graph Templates' : 'NOTE: Performing Check of Graph Templates');

		$damagedGraphIds = db_fetch_assoc("SELECT DISTINCT graph_template_id FROM graph_template_input WHERE hash=''");

		if (is_array($damagedGraphIds) && cacti_sizeof($damagedGraphIds) > 0) {
			foreach ($damagedGraphIds as $id) {
				$name = (string) db_fetch_cell_prepared('SELECT name FROM graph_templates WHERE id = ?', [$id['graph_template_id']]);
				$out->line("NOTE: Graph Template '$name' is Damaged and can be repaired");
			}

			$damagedGraphs = db_fetch_assoc("SELECT * FROM graph_template_input WHERE hash=''");

			if (is_array($damagedGraphs) && cacti_sizeof($damagedGraphs) > 0) {
				$out->line("NOTE: -- Damaged Graph Templates Objects Found is '" . cacti_sizeof($damagedGraphs) . "'");

				if ($execute) {
					foreach ($damagedGraphs as $template) {
						$hash = get_hash_graph_template(0, 'graph_template_input');
						db_execute_prepared('UPDATE graph_template_input SET hash = ? WHERE id = ?', [$hash, $template['id']]);
					}
				}
			}
		} else {
			$out->line('NOTE: No Damaged Graph Templates Found');
		}

		return 0;
	}
}
