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
 * Native replacement for cli/remove_broken_graphs.php (graph:remove-broken).
 */
final class RemoveBrokenGraphsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Remove Broken Graphs Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph:remove-broken',
			Text::__('Report or remove broken graphs that lack data sources.'),
			'remove_broken_graphs',
			[
				new Flag('report', Text::__('Display Graph Templates and counts of broken graphs.')),
				new Flag('remove', Text::__('Remove broken graphs reported by --report.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$report = $in->flag('report');
		$remove = $in->flag('remove');

		if ($report && $remove) {
			$out->fail('ERROR: The options --report and --remove are mutually exclusive');

			return 1;
		}

		if (!$report && !$remove) {
			$report = true;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$out->line('Running Query to find Broken Graphs.  This Query may run for some time depending the number of Graph in your System');

		$sql = "SELECT name, graph_template_id, graphs, local_graph_ids
			FROM (
				SELECT graph_template_id, GROUP_CONCAT(DISTINCT local_graph_id SEPARATOR ', ') AS local_graph_ids, COUNT(DISTINCT local_graph_id) AS graphs
				FROM graph_templates_item
				WHERE local_graph_id > 0
				AND graph_template_id > 0
				AND task_item_id > 0
				AND task_item_id NOT IN (
					SELECT id
					FROM data_template_rrd
					WHERE local_data_id > 0
				)
				GROUP BY graph_template_id
			) AS gti
			INNER JOIN graph_templates AS gt
			ON gt.id = gti.graph_template_id";

		$entries = db_fetch_assoc($sql);

		if (is_array($entries) && cacti_sizeof($entries) > 0) {
			$out->line('There are ' . cacti_sizeof($entries) . ' Graph Templates with Broken Graphs.');
			$out->line('-------------------------------------------------------------------------------------');
			$out->line($report ? 'Broken Graph Report' : 'Broken Graph Report Removal');
			$out->line('-------------------------------------------------------------------------------------');

			foreach ($entries as $e) {
				if ($report) {
					$out->line(sprintf("Graph Template: %s, Contains '%s' broken Graphs", $e['name'], $e['graphs']));
					$out->line('Graphs:');
					$out->line('-------------------------------------------------------------------------------------');
					$out->line(wordwrap((string) $e['local_graph_ids'], 75, PHP_EOL));
					$out->line('-------------------------------------------------------------------------------------');
				} else {
					$out->line('-------------------------------------------------------------------------------------');
					$out->line(sprintf("Started removing '%s' broken Graphs for Graph Template %s", $e['graphs'], $e['name']));
					$out->line('-------------------------------------------------------------------------------------');

					foreach (explode(', ', (string) $e['local_graph_ids']) as $localGraphIdRaw) {
						$localGraphId = (int) $localGraphIdRaw;
						$title        = (string) get_graph_title_cache($localGraphId);
						$out->line(sprintf('Removing Graph %s, "%s"', $title, $localGraphId));
						$graphIdMap = [$localGraphId => $localGraphId];
						api_delete_graphs($graphIdMap, 2);
					}

					$out->line('-------------------------------------------------------------------------------------');
					$out->line(sprintf('Completed removing Graphs for Graph Template %s', $e['name']));
				}
			}
		} else {
			$out->result('There are no Graph Templates with Broken Graphs.');
		}

		return 0;
	}
}
