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
use Cacti\Console\Help;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/add_tree.php (tree:add).
 */
final class AddTreeCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Tree Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'tree:add',
			Text::__('Add a Cacti graph tree or tree node (header, host, site, or graph).'),
			'add_tree',
			[
				new Setting('type', Text::__('Entity type: tree or node.'), 'TYPE', ''),
				new Setting('name', Text::__('Tree or header node name.'), 'NAME', ''),
				new Setting('sort-method', Text::__('Sort method: manual, alpha, natural, numeric.'), 'METHOD', 'alpha'),
				new Setting('parent-node', Text::__('Parent node ID (0 for root).'), 'ID', '0'),
				new Setting('tree-id', Text::__('Target tree ID.'), 'ID', '0'),
				new Setting('node-type', Text::__('Node type: header, graph, host, or site.'), 'TYPE', ''),
				new Setting('graph-id', Text::__('Graph ID for graph nodes.'), 'ID', '0'),
				new Setting('host-id', Text::__('Host ID for host nodes or --list-graphs.'), 'ID', '0'),
				new Setting('site-id', Text::__('Site ID for site nodes.'), 'ID', '0'),
				new Setting('host-group-style', Text::__('Host grouping style: 1 (Graph Template) or 2 (Data Query Index).'), 'STYLE', '1'),
				CommandOptions::listHosts(),
				new Flag('list-trees', Text::__('List existing trees.')),
				new Flag('list-nodes', Text::__('List nodes in --tree-id.')),
				new Flag('list-graphs', Text::__('List graphs for --host-id.')),
				new Flag('list-sites', Text::__('List existing sites.')),
				CommandOptions::quiet(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// add_tree.php printed its help when it was given nothing
		if (InvocationArgv::toArgv($in) === []) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_tree.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$quietMode      = $in->flag('quiet');
		$type           = trim((string) $in->setting('type'));
		$name           = trim((string) $in->setting('name'));
		$sortMethod     = trim((string) $in->setting('sort-method'));
		$parentNode     = filter_var($in->setting('parent-node'), FILTER_VALIDATE_INT);
		$treeId         = filter_var($in->setting('tree-id'), FILTER_VALIDATE_INT);
		$nodeType       = trim((string) $in->setting('node-type'));
		$graphId        = filter_var($in->setting('graph-id'), FILTER_VALIDATE_INT);
		$hostId         = filter_var($in->setting('host-id'), FILTER_VALIDATE_INT);
		$siteId         = filter_var($in->setting('site-id'), FILTER_VALIDATE_INT);
		$hostGroupStyle = filter_var($in->setting('host-group-style'), FILTER_VALIDATE_INT);

		if ($parentNode === false || $parentNode < 0 || $treeId === false || $treeId < 0 ||
			$graphId       === false || $graphId < 0 || $hostId === false || $hostId < 0 || $siteId === false || $siteId < 0) {
			$out->fail('Tree, parent, graph, host and site IDs must be non-negative integers.');

			return 1;
		}

		$sortMethods = ['manual' => 1, 'alpha' => 2, 'natural' => 4, 'numeric' => 3];
		$nodeTypes   = ['header' => 1, 'graph' => 2, 'host' => 3, 'site' => 3];

		$hosts = getHosts();
		$sites = getSites();

		if ($in->flag('list-sites')) {
			displaySites($sites, $quietMode);

			return 0;
		}

		if ($in->flag('list-hosts')) {
			displayHosts($hosts, $quietMode);

			return 0;
		}

		if ($in->flag('list-trees')) {
			displayTrees($quietMode);

			return 0;
		}

		if ($in->flag('list-nodes')) {
			if ($treeId === 0) {
				$out->fail('ERROR: You must supply a tree_id before you can list its nodes');
				$out->hint('Try --list-trees');

				return 1;
			}

			displayTreeNodes($treeId, $nodeType, $parentNode, $quietMode);

			return 0;
		}

		if ($in->flag('list-graphs')) {
			if ($hostId <= 0) {
				$out->fail('ERROR: You must supply a host_id before you can list its graphs');
				$out->hint('Try --list-hosts');

				return 1;
			}

			displayHostGraphs($hostId, $quietMode);

			return 0;
		}

		if ($type === 'tree') {
			if ($name === '') {
				$out->fail('ERROR: You must supply a name with --name');

				return 1;
			}

			if (!isset($sortMethods[$sortMethod])) {
				$out->fail("ERROR: Invalid sort-method: ($sortMethod)");

				return 1;
			}

			$existsAlready = db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE name = ?', [$name]);

			if ($existsAlready) {
				$out->fail("ERROR: Not adding tree - it already exists - tree-id: ($existsAlready)");

				return 1;
			}

			$savedId = sql_save(
				[
					'id'        => 0,
					'name'      => $name,
					'sort_type' => $sortMethods[$sortMethod],
				],
				'graph_tree'
			);

			if ($savedId === false || (int) $savedId <= 0) {
				$out->fail('Failed to save tree.');

				return 1;
			}

			$treeId = (int) $savedId;
			api_tree_sort_branch(0, $treeId);
			$out->result("Tree Created - tree-id: ($treeId)");

			return 0;
		}

		if ($type === 'node') {
			if (!isset($nodeTypes[$nodeType])) {
				$out->fail("ERROR: Invalid node-type: ($nodeType)");

				return 1;
			}

			if ($treeId === 0 || !db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE id = ?', [$treeId])) {
				$out->fail("Invalid tree ID ($treeId)");

				return 1;
			}

			$itemType = $nodeTypes[$nodeType];

			if ($parentNode > 0) {
				$parentExists = db_fetch_cell_prepared(
					'SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND id = ?',
					[$treeId, $parentNode]
				);

				if ($parentExists === false || $parentExists === null) {
					$out->fail("ERROR: parent-node $parentNode does not exist");

					return 1;
				}
			}

			if ($nodeType === 'header') {
				if ($name === '') {
					$out->fail('ERROR: You must supply a name with --name');

					return 1;
				}

				$graphId        = 0;
				$hostId         = 0;
				$siteId         = 0;
				$hostGroupStyle = 1;
			} elseif ($nodeType === 'graph') {
				$name           = '';
				$hostId         = 0;
				$siteId         = 0;
				$hostGroupStyle = 1;

				$graphs = db_fetch_assoc_prepared('SELECT id FROM graph_local WHERE graph_local.id = ?', [$graphId]);

				if (!is_array($graphs) || !cacti_sizeof($graphs)) {
					$out->fail("ERROR: No such graph-id ($graphId) exists. Try --list-graphs");

					return 1;
				}
			} elseif ($nodeType === 'site') {
				$graphId = 0;
				$hostId  = 0;
				$name    = '';

				if (!isset($sites[$siteId])) {
					$out->fail("ERROR: No such site-id ($siteId) exists. Try --list-sites");

					return 1;
				}
			} else {
				$graphId = 0;
				$siteId  = 0;
				$name    = '';

				if (!isset($hosts[$hostId])) {
					$out->fail("ERROR: No such host-id ($hostId) exists. Try --list-hosts");

					return 1;
				}
			}

			if ($hostGroupStyle !== 1 && $hostGroupStyle !== 2) {
				$out->fail('ERROR: Host Group Style must be 1 or 2 (Graph Template or Data Query Index)');

				return 1;
			}

			$nodeId = api_tree_item_save(
				0,
				$treeId,
				$itemType,
				$parentNode,
				$name,
				$graphId,
				$hostId,
				$siteId,
				$hostGroupStyle,
				$sortMethods[$sortMethod] ?? 2,
				false
			);

			if ($nodeId === false || $nodeId <= 0) {
				$out->fail('Failed to add tree node.');

				return 1;
			}

			$out->result("Added Node node-id: ($nodeId)");

			return 0;
		}

		$out->fail("ERROR: Unknown type: ($type)");

		return 1;
	}
}
