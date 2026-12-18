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
use Cacti\Console\Output\Console;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/remove_graphs.php (graph:remove).
 */
final class RemoveGraphsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Remove Graphs Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph:remove',
			Text::__('Remove Cacti graphs matching host, template, or regex filters.'),
			'remove_graphs',
			[
				new RepeatableSetting('host-id', Text::__('Device ID to filter (repeatable).'), 'ID'),
				new RepeatableSetting('host-template-id', Text::__('Device Template ID to filter (repeatable).'), 'ID'),
				new RepeatableSetting('graph-template-id', Text::__('Graph Template ID to filter (repeatable).'), 'ID'),
				new RepeatableSetting('graph-id', Text::__('Graph ID to filter (repeatable).'), 'ID'),
				new RepeatableSetting('graph-regex', Text::__('Graph title regex to filter (repeatable).'), 'REGEX', allowSeparateDashValue: false),
				new Flag('all', Text::__('Remove all graphs regardless of filters.')),
				new Flag('preserve', Text::__('Preserve data sources instead of removing them.')),
				new Flag('force', Text::__('Actually remove matching graphs.')),
				new Flag('list', Text::__('List matching graphs without removing them.')),
				CommandOptions::listHosts(),
				new Flag('list-host-templates', Text::__('List existing device templates.')),
				CommandOptions::listGraphTemplates(),
				CommandOptions::quiet(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, Console $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		ini_set('max_execution_time', '0');
		ini_set('memory_limit', '-1');

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$list  = $in->flag('list');
		$force = $in->flag('force');

		if ($list && $force) {
			$out->fail('The --list and --force options are mutually exclusive.  Pick one or the other.');

			return 1;
		}

		$hostTemplateIds  = $in->settings('host-template-id');
		$graphTemplateIds = $in->settings('graph-template-id');
		$hostIds          = $in->settings('host-id');
		$graphIds         = $in->settings('graph-id');
		$regexes          = $in->settings('graph-regex');
		$all              = $in->flag('all');
		$preserve         = $in->flag('preserve');
		$quietMode        = $in->flag('quiet');

		foreach ($regexes as $item) {
			if ($item === '') {
				$out->fail('Graph Regex must not be empty');

				return 1;
			}

			$valid = validate_is_regex($item);

			if ($valid !== true) {
				$out->fail("Regex specified '$item', is not a valid Regex: $valid");

				return 1;
			}
		}

		foreach ($hostTemplateIds as $id) {
			if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id <= 0) {
				$out->fail("FATAL: Host Template ID $id is invalid");

				return 1;
			}
		}

		foreach ($graphTemplateIds as $id) {
			if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id <= 0) {
				$out->fail("FATAL: Graph Template ID $id is invalid");

				return 1;
			}
		}

		foreach ($hostIds as $id) {
			if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id < 0) {
				$out->fail("FATAL: Host ID $id is invalid");

				return 1;
			}
		}

		foreach ($graphIds as $id) {
			if (filter_var($id, FILTER_VALIDATE_INT) === false || (int) $id <= 0) {
				$out->fail("FATAL: Graph ID $id is invalid");

				return 1;
			}
		}

		if ($in->flag('list-hosts')) {
			displayHosts(getHosts($hostTemplateIds), $quietMode);

			return 0;
		}

		if ($in->flag('list-host-templates')) {
			displayHostTemplates(getHostTemplates(), $quietMode);

			return 0;
		}

		if ($in->flag('list-graph-templates')) {
			displayGraphTemplates(getGraphTemplatesByHostTemplate($hostTemplateIds), $quietMode);

			return 0;
		}

		$sqlWhere  = 'WHERE gl.id > 0';
		$sqlJoin   = '';
		$params    = [];
		$allOption = true;

		if ($hostIds !== [] && !$all) {
			$placeholders = implode(',', array_fill(0, count($hostIds), '?'));
			$sqlWhere .= " AND gl.host_id IN ($placeholders)";
			$params       = array_merge($params, array_map('intval', $hostIds));
			$allOption    = false;
		}

		if ($hostTemplateIds !== [] && !$all) {
			$placeholders = implode(',', array_fill(0, count($hostTemplateIds), '?'));
			$sqlJoin      = 'INNER JOIN host AS h ON h.id = gl.host_id';
			$sqlWhere .= " AND h.host_template_id IN ($placeholders)";
			$params       = array_merge($params, array_map('intval', $hostTemplateIds));
			$allOption    = false;
		}

		if ($graphTemplateIds !== [] && !$all) {
			$placeholders = implode(',', array_fill(0, count($graphTemplateIds), '?'));
			$sqlWhere .= " AND gl.graph_template_id IN ($placeholders)";
			$params       = array_merge($params, array_map('intval', $graphTemplateIds));
			$allOption    = false;
		}

		if ($graphIds !== [] && !$all) {
			$placeholders = implode(',', array_fill(0, count($graphIds), '?'));
			$sqlWhere .= " AND gl.id IN ($placeholders)";
			$params       = array_merge($params, array_map('intval', $graphIds));
			$allOption    = false;
		}

		if ($regexes !== [] && !$all) {
			$clauses = [];

			foreach ($regexes as $r) {
				$clauses[] = 'title_cache RLIKE ?';
				$params[]  = $r;
			}

			$sqlWhere .= ' AND (' . implode(' OR ', $clauses) . ')';
			$allOption = false;
		}

		if ($allOption && !$all && !$list) {
			$out->fail('ERROR: The options specified will remove all graphs.  To do this you must use the --all option.  Exiting');

			return 1;
		}

		$graphs = db_fetch_assoc_prepared(
			"SELECT gl.id, gtg.title_cache
			FROM graph_local AS gl
			INNER JOIN graph_templates_graph AS gtg ON gl.id = gtg.local_graph_id
			$sqlJoin
			$sqlWhere",
			$params
		);

		if (!is_array($graphs) || !cacti_sizeof($graphs)) {
			$out->warn('No matching Graphs found.');

			return 1;
		}

		$out->line('There are ' . cacti_sizeof($graphs) . ' Graphs to Remove.' . (!$force ? '  Use the --force option to remove these Graphs.' : ''));

		if ($list) {
			$out->line("ID\tGraphName");

			foreach ($graphs as $graph) {
				$out->line($graph['id'] . "\t" . $graph['title_cache']);
			}
		} elseif ($force) {
			$localGraphIds = array_rekey($graphs, 'id', 'id');

			if ($preserve) {
				$out->line('  Data Sources will be preserved.');
				$deleteType = 1;
			} else {
				$out->line('  Data Sources will be removed if possible.');
				$deleteType = 2;
			}

			api_delete_graphs($localGraphIds, $deleteType);
			$out->result('Delete Operation Completed');
		} else {
			$out->hint('  Use the --list option to view the list of Graphs');
		}

		return 0;
	}
}
