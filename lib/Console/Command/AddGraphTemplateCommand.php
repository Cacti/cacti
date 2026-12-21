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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/add_graph_template.php (graph-template:add).
 */
final class AddGraphTemplateCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Graph Template Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'graph-template:add',
			Text::__('Associate a Graph Template with a Cacti host.'),
			'add_graph_template',
			[
				CommandOptions::hostId(),
				new Setting('graph-template-id', Text::__('Numerical ID of the graph template to add.'), 'ID', ''),
				CommandOptions::listHosts(),
				CommandOptions::listGraphTemplates(),
				CommandOptions::quietOutput(),
				CommandOptions::debugOutput(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// add_graph_template.php printed its help when it was given nothing
		if (InvocationArgv::toArgv($in) === []) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_automation.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/api_device.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/snmp.php';
		require_once CACTI_PATH_LIBRARY . '/sort.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$quietMode = $in->flag('quiet');

		if ($in->flag('list-hosts')) {
			displayHosts(getHosts(), $quietMode);

			return 0;
		}

		if ($in->flag('list-graph-templates')) {
			displayGraphTemplates(getGraphTemplates(), $quietMode);

			return 0;
		}

		$hostIdRaw          = trim((string) $in->setting('host-id'));
		$graphTemplateIdRaw = trim((string) $in->setting('graph-template-id'));

		if ($hostIdRaw === '' || !is_numeric($hostIdRaw)) {
			$out->fail('ERROR: You must supply a valid host-id for all hosts!');

			return 1;
		}

		if ($graphTemplateIdRaw === '' || !is_numeric($graphTemplateIdRaw)) {
			$out->fail('ERROR: You must supply a valid graph-template-id for all hosts!');

			return 1;
		}

		$hostId          = (int) $hostIdRaw;
		$graphTemplateId = (int) $graphTemplateIdRaw;

		$hostName = db_fetch_cell_prepared('SELECT hostname FROM host WHERE id = ?', [$hostId]);

		if ($hostName === false || $hostName === null) {
			$out->fail("ERROR: Unknown Host Id ($hostId)");

			return 1;
		}

		$graphTemplateName = db_fetch_cell_prepared('SELECT name FROM graph_templates WHERE id = ?', [$graphTemplateId]);

		if ($graphTemplateName === false || $graphTemplateName === null) {
			$out->fail("ERROR: Unknown Graph Template Id ($graphTemplateId)");

			return 1;
		}

		$existsAlready = db_fetch_cell_prepared(
			'SELECT host_id FROM host_graph WHERE graph_template_id = ? AND host_id = ?',
			[$graphTemplateId, $hostId]
		);

		if ($existsAlready !== false && (int) $existsAlready > 0) {
			$out->fail("ERROR: Graph Template is already associated for host: ($hostId: $hostName) - graph-template: ($graphTemplateId: $graphTemplateName)");

			return 1;
		}

		$failure = "ERROR: Failed to add this graph template for host: ($hostId: $hostName) - graph-template: ($graphTemplateId: $graphTemplateName)";
		$saved   = db_execute_prepared(
			'REPLACE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)',
			[$hostId, $graphTemplateId]
		);

		if ($saved === false) {
			$out->fail($failure);

			return 1;
		}

		if ($hostId > 0) {
			object_cache_get_totals('device_state', $hostId);
		}

		automation_hook_graph_template($hostId, $graphTemplateId);

		if ($hostId > 0) {
			object_cache_get_totals('device_state', $hostId, true);
			object_cache_update_totals('diff');
		}

		api_plugin_hook_function(
			'add_graph_template_to_host',
			[
				'host_id'           => $hostId,
				'graph_template_id' => $graphTemplateId,
			]
		);

		if (is_error_message()) {
			$out->fail($failure);

			return 1;
		}

		$out->result("Success: Graph Template associated for host: ($hostId: $hostName) - graph-template: ($graphTemplateId: $graphTemplateName)");

		return 0;
	}
}
