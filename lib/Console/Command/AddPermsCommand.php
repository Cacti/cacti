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
 * Native replacement for cli/add_perms.php (permissions:add).
 */
final class AddPermsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Permissions Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'permissions:add',
			Text::__('Grant a Cacti user permission to a graph, tree, host, or graph template.'),
			'add_perms',
			[
				new Setting('user-id', Text::__('Target user ID.'), 'ID', '0'),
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

		$userId       = (int) $in->setting('user-id');
		$itemTypeName = (string) $in->setting('item-type');
		$itemId       = (int) $in->setting('item-id');
		$hostId       = (int) $in->setting('host-id');
		$quietMode    = $in->flag('quiet');

		$listResult = PermissionsHelper::handleListingFlags($in, $out, $hostId, $quietMode);

		if ($listResult !== null) {
			return $listResult;
		}

		$userIds = [];

		if ($userId > 0) {
			if (db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', [$userId])) {
				$userIds[] = $userId;
			} else {
				$out->fail("ERROR: Invalid Userid: ($userId)");

				return 1;
			}
		}

		$itemType = PermissionsHelper::resolveAndValidateItem($itemTypeName, $itemId, $out);

		if ($itemType === null) {
			return 1;
		}

		foreach ($userIds as $id) {
			db_execute_prepared(
				'REPLACE INTO user_auth_perms (user_id, item_id, type) VALUES (?, ?, ?)',
				[$id, $itemId, $itemType]
			);

			reset_user_perms((int) $id);
		}

		return 0;
	}
}
