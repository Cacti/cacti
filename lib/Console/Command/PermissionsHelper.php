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

use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Shared listing and item validation helpers for user/group permission commands.
 */
final class PermissionsHelper {
	/** @var array<string, int> */
	public const ITEM_TYPES = [
		'graph'          => 1,
		'tree'           => 2,
		'host'           => 3,
		'graph_template' => 4,
	];

	/**
	 * Handle --list-* flags if any are present.
	 *
	 * @return int|null Exit code if a listing flag was handled, null otherwise.
	 */
	public static function handleListingFlags(Invocation $in, CommandConsole $out, int $hostId, bool $quietMode): ?int {
		if ($in->flag('list-groups')) {
			displayGroups($quietMode);

			return 1;
		}

		if ($in->flag('list-users')) {
			displayUsers($quietMode);

			return 1;
		}

		if ($in->flag('list-trees')) {
			displayTrees($quietMode);

			return 1;
		}

		if ($in->flag('list-hosts')) {
			$hosts = getHosts();
			displayHosts($hosts, $quietMode);

			return 1;
		}

		if ($in->flag('list-graphs')) {
			if ($hostId === 0 || !db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$hostId])) {
				$out->fail('ERROR: You must supply a valid host_id before you can list its graphs');
				$out->hint('Try --list-hosts');

				return 1;
			}

			displayHostGraphs($hostId, $quietMode);

			return 1;
		}

		if ($in->flag('list-graph-templates')) {
			$graphTemplates = getGraphTemplates();
			displayGraphTemplates($graphTemplates, $quietMode);

			return 1;
		}

		return null;
	}

	/**
	 * Resolve and validate item type and item ID.
	 *
	 * @return int|null Resolved numeric item type, or null on validation failure.
	 */
	public static function resolveAndValidateItem(string $itemTypeName, int $itemId, CommandConsole $out): ?int {
		if ($itemTypeName === '') {
			$out->fail('ERROR: --item-type missing. Please specify.');

			return null;
		}

		if (!isset(self::ITEM_TYPES[$itemTypeName])) {
			$out->fail("ERROR: Invalid Item Type: ($itemTypeName)");

			return null;
		}

		$itemType = self::ITEM_TYPES[$itemTypeName];

		if ($itemId === 0) {
			$out->fail('ERROR: --item-id missing. Please specify.');

			return null;
		}

		$valid = match ($itemType) {
			1 => db_fetch_cell_prepared('SELECT local_graph_id FROM graph_templates_graph WHERE local_graph_id = ?', [$itemId]),
			2 => db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE id = ?', [$itemId]),
			3 => db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$itemId]),
			4 => db_fetch_cell_prepared('SELECT id FROM graph_templates WHERE id = ?', [$itemId]),
		};

		if (!$valid) {
			$label = match ($itemType) {
				1 => 'Graph',
				2 => 'Tree',
				3 => 'Host',
				4 => 'Graph Template',
			};
			$out->fail("ERROR: Invalid {$label} item id: ($itemId)");

			return null;
		}

		return $itemType;
	}
	/** @return list<Setting|Flag> */
	public static function parameters(): array {
		return [
			new Setting('item-type', Text::__('Item type: graph, tree, host, or graph_template.'), 'TYPE', ''),
			new Setting('item-id', Text::__('Target item ID.'), 'ID', '0'),
			new Setting('host-id', Text::__('Host ID used with --list-graphs.'), 'ID', '0'),
			new Flag('list-groups', Text::__('List existing groups.')),
			new Flag('list-users', Text::__('List existing users.')),
			new Flag('list-trees', Text::__('List existing trees.')),
			new Flag('list-hosts', Text::__('List existing hosts.')),
			new Flag('list-graphs', Text::__('List graphs for --host-id.')),
			new Flag('list-graph-templates', Text::__('List existing graph templates.')),
			new Flag('quiet', Text::__('Suppress headers when listing.'), ['q']),
		];
	}
}
