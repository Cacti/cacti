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
 * Native replacement for cli/poller_graphs_reapply_names.php (poller:graphs:reapply-names).
 */
final class PollerGraphsReapplyNamesCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Reapply graph Names Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'poller:graphs:reapply-names',
			Text::__('Reapply Cacti graph naming rules to existing graphs in bulk.'),
			'poller_graphs_reapply_names',
			[
				...ReapplyNameFilter::parameters(Text::__('Graph Template name or Graph title filter.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';

		ini_set('max_execution_time', '0');

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$filter = (string) $in->setting('filter');
		$debug  = $in->flag('debug');

		$sqlWhere = '';
		$params   = [];

		if ($filter !== '') {
			$like      = '%' . $filter . '%';
			$sqlWhere .= 'AND (graph_templates_graph.title_cache LIKE ? OR graph_templates.name LIKE ?)';
			$params    = [$like, $like];
		}

		$hosts = ReapplyNameFilter::hosts($in);

		if ($hosts === null) {
			$out->fail("You must specify either a host_id or 'all' to proceed.");

			return 1;
		}

		if ($hosts !== []) {
			$placeholders = implode(', ', array_fill(0, count($hosts), '?'));
			$sqlWhere .= " AND graph_local.host_id IN ($placeholders)";
			$params = array_merge($params, $hosts);
		}

		$graphs = db_fetch_assoc_prepared(
			"SELECT graph_templates_graph.id, graph_templates_graph.local_graph_id,
				graph_templates_graph.height, graph_templates_graph.width,
				graph_templates_graph.title_cache, graph_templates.name, graph_local.host_id
			FROM (graph_local, graph_templates_graph)
			LEFT JOIN graph_templates ON (graph_local.graph_template_id = graph_templates.id)
			WHERE graph_local.id = graph_templates_graph.local_graph_id
			$sqlWhere",
			$params
		);

		$out->warn('WARNING: Do not interrupt this script.  Interrupting during rename can cause issues');

		if ($debug) {
			$out->line("DEBUG: There are '" . cacti_sizeof($graphs) . "' Graphs to rename");
		}

		foreach ($graphs as $graph) {
			if (!$debug) {
				$out->line('.', newline: false);
			} else {
				$out->line("DEBUG: Graph Name '" . $graph['title_cache'] . "' starting");
			}

			api_reapply_suggested_graph_title((int) $graph['local_graph_id']);
			update_graph_title_cache((int) $graph['local_graph_id']);

			if ($debug) {
				$out->line("DEBUG: Graph Rename Done for Graph '" . $graph['title_cache'] . "'");
			}
		}

		if (!$debug && cacti_sizeof($graphs) > 0) {
			$out->line('');
		}

		return 0;
	}
}
