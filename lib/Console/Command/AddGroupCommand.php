<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

declare(strict_types = 1);

namespace Cacti\Console\Command;

use Cacti\Console\CactiBootstrap;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/add_group.php (group:add).
 */
final class AddGroupCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Add Permissions Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'group:add',
			Text::__('Add a Cacti user group or list existing groups, users, or hosts.'),
			'add_group',
			[
				new Setting('type', Text::__('Action type: add_group.'), 'TYPE', ''),
				new Setting('group-id', Text::__('Existing group ID to verify.'), 'ID', '0'),
				new Setting('name', Text::__('Group name.'), 'NAME', ''),
				new Setting('description', Text::__('Group description.'), 'DESC', ''),
				new Flag('list-groups', Text::__('List existing groups.')),
				new Flag('list-users', Text::__('List existing users.')),
				new Flag('list-hosts', Text::__('List existing devices.')),
				CommandOptions::quiet(),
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

		$quiet = $in->flag('quiet');

		if ($in->flag('list-groups')) {
			displayGroups($quiet);

			return 1;
		}

		if ($in->flag('list-users')) {
			displayUsers($quiet);

			return 1;
		}

		if ($in->flag('list-hosts')) {
			displayHosts(getHosts(), $quiet);

			return 1;
		}

		$groupId = (int) $in->setting('group-id');

		if ($groupId > 0 && !db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE id = ?', [$groupId])) {
			$out->fail("Invalid Groupid: ($groupId)");

			return 1;
		}

		if ((string) $in->setting('type') !== 'add_group') {
			$out->fail("You must specify --type='add_group'");

			return 1;
		}

		$name        = trim((string) $in->setting('name'));
		$description = trim((string) $in->setting('description'));

		if ($name === '') {
			$out->fail('You must supply a name with --name');

			return 1;
		}

		if ($description === '') {
			$out->fail('You must supply a description with --description');

			return 1;
		}

		$existsAlready = db_fetch_cell_prepared('SELECT id FROM user_auth_group WHERE name = ?', [$name]);

		if ($existsAlready) {
			$out->fail("Not adding group - it already exists - group-id: ($existsAlready)");

			return 1;
		}

		$groupOpts = [
			'id'                     => 0,
			'name'                   => $name,
			'description'            => $description,
			'graph_settings'         => 'on',
			'login_opts'             => 1,
			'show_tree'              => 2,
			'show_list'              => 3,
			'show_preview'           => 2,
			'policy_graphs'          => 2,
			'policy_trees'           => 2,
			'policy_hosts'           => 2,
			'policy_graph_templates' => 1,
			'enabled'                => 'on',
		];

		$savedId = sql_save($groupOpts, 'user_auth_group');

		if ($savedId === false) {
			$out->fail('Failed to save group.');

			return 1;
		}

		$out->result("Group Created - Group-id: ($savedId)");

		return 0;
	}
}
