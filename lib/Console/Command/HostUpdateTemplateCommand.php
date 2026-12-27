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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/host_update_template.php (device:update-template).
 */
final class HostUpdateTemplateCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Retemplate Host Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'device:update-template',
			Text::__('Update Cacti devices with the latest Device Template.'),
			'host_update_template',
			[
				new Setting('host-id', Text::__("The host_id to reapply templates to, or 'all'."), 'ID|all', ''),
				new Setting('host-template', Text::__('Device Template ID to refresh.'), 'ID', ''),
				new Setting('host-template-id', Text::__('Alias for --host-template.'), 'ID', ''),
				new Flag('list-host-templates', Text::__('List all available Device Templates.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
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

		ini_set('max_execution_time', '0');

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		if ($in->flag('list-host-templates')) {
			displayHostTemplates(getHostTemplates());

			return 0;
		}

		$hostIdRaw       = (string) $in->setting('host-id');
		$hostTemplateRaw = (string) $in->setting('host-template-id');

		if ($hostTemplateRaw === '') {
			$hostTemplateRaw = (string) $in->setting('host-template');
		}

		$params = [];

		if (cacti_strtolower($hostIdRaw) === 'all') {
			$sqlWhere = '';
		} elseif (is_numeric($hostIdRaw) && (int) $hostIdRaw > 0) {
			$sqlWhere = ' WHERE id = ?';
			$params[] = (int) $hostIdRaw;
		} else {
			$out->fail("ERROR: You must specify either a host_id or 'all' to proceed.");

			return 1;
		}

		if (!is_numeric($hostTemplateRaw) || (int) $hostTemplateRaw <= 0) {
			$out->fail('ERROR: You must specify a Host Template to proceed.');

			return 1;
		}

		$hostTemplateId = (int) $hostTemplateRaw;
		$sqlWhere .= ($sqlWhere !== '' ? ' AND' : 'WHERE') . ' host_template_id = ?';
		$params[]       = $hostTemplateId;

		$exists = (int) db_fetch_cell_prepared('SELECT id FROM host_template WHERE id = ?', [$hostTemplateId]);

		if ($exists <= 0) {
			$out->fail('ERROR: The selected Host Template does not exist, try --list-host-templates');

			return 1;
		}

		$hosts = db_fetch_assoc_prepared("SELECT * FROM host $sqlWhere", $params);

		if (cacti_sizeof($hosts) > 0) {
			foreach ($hosts as $host) {
				$hostIdVal = (int) $host['id'];
				$out->line("NOTE: Updating Host '" . $host['description'] . "'");

				$snmpQueries = db_fetch_assoc_prepared(
					'SELECT snmp_query_id FROM host_template_snmp_query WHERE host_template_id = ?',
					[$host['host_template_id']]
				);

				if (cacti_sizeof($snmpQueries) > 0) {
					$out->line("NOTE: Updating Data Queries. There were '" . cacti_sizeof($snmpQueries) . "' Found");

					foreach ($snmpQueries as $snmpQuery) {
						$out->line("NOTE: Updating Data Query ID '" . $snmpQuery['snmp_query_id'] . "'");

						db_execute_prepared(
							'INSERT IGNORE INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (?, ?, ?)',
							[$hostIdVal, $snmpQuery['snmp_query_id'], DATA_QUERY_AUTOINDEX_BACKWARDS_UPTIME]
						);

						run_data_query($hostIdVal, (int) $snmpQuery['snmp_query_id']);
					}
				}

				if ($hostIdVal > 0) {
					object_cache_get_totals('device_state', $hostIdVal);
				}

				$graphTemplates = db_fetch_assoc_prepared(
					'SELECT graph_template_id FROM host_template_graph WHERE host_template_id = ?',
					[$host['host_template_id']]
				);

				if (cacti_sizeof($graphTemplates) > 0) {
					$out->line("NOTE: Updating Graph Templates. There were '" . cacti_sizeof($graphTemplates) . "' Found");

					foreach ($graphTemplates as $graphTemplate) {
						db_execute_prepared(
							'INSERT IGNORE INTO host_graph (host_id, graph_template_id) VALUES (?, ?)',
							[$hostIdVal, $graphTemplate['graph_template_id']]
						);

						automation_hook_graph_template($hostIdVal, (int) $graphTemplate['graph_template_id']);

						api_plugin_hook_function(
							'add_graph_template_to_host',
							[
								'host_id'           => $hostIdVal,
								'graph_template_id' => $graphTemplate['graph_template_id'],
							]
						);
					}
				}

				if ($hostIdVal > 0) {
					object_cache_get_totals('device_state', $hostIdVal, true);
					object_cache_update_totals('diff');
				}
			}
		}

		return 0;
	}
}
