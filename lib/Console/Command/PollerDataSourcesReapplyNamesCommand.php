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
 * Native replacement for cli/poller_data_sources_reapply_names.php (poller:data-sources:reapply-names).
 */
final class PollerDataSourcesReapplyNamesCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Reapply Data Source Names Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'poller:data-sources:reapply-names',
			Text::__('Recalculate Data Source names for selected hosts and filters.'),
			'poller_data_sources_reapply_names',
			[
				...ReapplyNameFilter::parameters(Text::__('Data Template name or Data Source title filter.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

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
			$sqlWhere .= 'AND (data_template_data.name_cache LIKE ? OR data_template_data.local_data_id LIKE ? OR data_template.name LIKE ? OR data_input.name LIKE ?)';
			$params    = [$like, $like, $like, $like];
		}

		$hosts = ReapplyNameFilter::hosts($in);

		if ($hosts === null) {
			$out->fail("You must specify either a host_id or 'all' to proceed.");

			return 1;
		}

		if ($hosts !== []) {
			$placeholders = implode(', ', array_fill(0, count($hosts), '?'));
			$sqlWhere .= " AND data_local.host_id IN ($placeholders)";
			$params = array_merge($params, $hosts);
		}

		$sql = "SELECT data_template_data.local_data_id, data_template_data.name_cache, data_template_data.active,
				data_input.name AS data_input_name, data_template.name AS data_template_name, data_local.host_id
			FROM (data_local, data_template_data)
			LEFT JOIN data_input ON (data_input.id = data_template_data.data_input_id)
			LEFT JOIN data_template ON (data_local.data_template_id = data_template.id)
			WHERE data_local.id = data_template_data.local_data_id
			$sqlWhere";

		$dataSources = db_fetch_assoc_prepared($sql, $params);

		if (cacti_sizeof($dataSources) > 0) {
			$out->warn('WARNING: Do not interrupt this script.  Interrupting during rename can cause issues');

			if ($debug) {
				$out->line("DEBUG: There are '" . cacti_sizeof($dataSources) . "' Data Sources to rename");
			}

			foreach ($dataSources as $ds) {
				if (!$debug) {
					$out->line('.', newline: false);
				} else {
					$out->line("DEBUG: Data Source Name '" . $ds['name_cache'] . "' starting");
				}

				api_reapply_suggested_data_source_data((int) $ds['local_data_id']);
				update_data_source_title_cache((int) $ds['local_data_id']);

				if ($debug) {
					$out->line("DEBUG: Data Source Rename Done for Data Source '" . addslashes((string) get_data_source_title((int) $ds['local_data_id'])) . "'");
				}
			}

			if (!$debug) {
				$out->line('');
			}
		} else {
			$out->warn('WARNING: No Data Sources where found matching the selected criteria.');
		}

		return 0;
	}
}
