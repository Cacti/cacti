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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/add_group_perms.php (group:permissions:add).
 */
final class AddGroupPermsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Group Permissions Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'group:permissions:add',
			Text::__('Grant a Cacti user group permission to a graph, tree, host, or graph template.'),
			'add_group_perms',
			[
				new Setting('group-id', Text::__('Target user group ID.'), 'ID', '0'),
				...PermissionsHelper::parameters(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$groupId      = (int) $in->setting('group-id');
		$itemTypeName = (string) $in->setting('item-type');
		$itemId       = (int) $in->setting('item-id');
		$hostId       = (int) $in->setting('host-id');
		$quietMode    = $in->flag('quiet');

		$listResult = PermissionsHelper::handleListingFlags($in, $out, $hostId, $quietMode);

		if ($listResult !== null) {
			return $listResult;
		}

		if ($groupId > 0 && !db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE id = ?', [$groupId])) {
			$out->fail("ERROR: Invalid Groupid: ($groupId)");

			return 1;
		}

		$itemType = PermissionsHelper::resolveAndValidateItem($itemTypeName, $itemId, $out);

		if ($itemType === null) {
			return 1;
		}

		// the table has no id column, so sql_save() would report false after a write
		$saved = db_execute_prepared(
			'REPLACE INTO user_auth_group_perms (group_id, item_id, type) VALUES (?, ?, ?)',
			[$groupId, $itemId, $itemType]
		);

		if ($saved === false) {
			$out->fail('ERROR: Failed to save group permissions');

			return 1;
		}

		// the members' cached permissions are rebuilt on their next request
		reset_group_perms($groupId);

		$groupName = (string) db_fetch_cell_prepared('SELECT name FROM user_auth_group WHERE id = ?', [$groupId]);
		$idName    = (string) db_fetch_cell_prepared('SELECT hostname FROM host WHERE id = ?', [$itemId]);

		$out->result("Group Permissions Created - Group-Name: ($groupId - \"$groupName\" ) Item-Type: ($itemType - $itemTypeName) Item-ID: ($itemId - $idName)");

		return 0;
	}
}
