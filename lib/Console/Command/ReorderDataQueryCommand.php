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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/reorder_data_query.php (data-query:reorder).
 */
final class ReorderDataQueryCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Reorder Data Query Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'data-query:reorder',
			Text::__('Re-order Cacti Data Queries for a device or system in batch mode.'),
			'reorder_data_query',
			[
				new Setting('host-id', Text::__("Device ID to reindex, or 'all'."), 'ID|all', 'all'),
				new Setting('id', Text::__('Alias for --host-id.'), 'ID|all', ''),
				new Setting('qid', Text::__("Data Query ID to reindex, or 'all'."), 'QID|all', ''),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, Console $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/snmp.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';

		ini_set('max_execution_time', '0');

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		$hostId = (string) $in->setting('id');

		if ($hostId === '') {
			$hostId = (string) $in->setting('host-id');
		}

		$queryId = (string) $in->setting('qid');
		$debug   = $in->flag('debug');

		$sqlWhere = "WHERE data_input_fields.type_code='output_type'";
		$params   = [];

		if (cacti_strtolower($hostId) === 'all') {
			// all hosts
		} elseif (is_numeric($hostId)) {
			$sqlWhere .= ' AND data_local.host_id = ?';
			$params[]  = (int) $hostId;
		} else {
			$out->fail("ERROR: You must specify either a host_id or 'all' to proceed.");

			return 1;
		}

		if (cacti_strtolower($queryId) === 'all') {
			// all queries
		} elseif (is_numeric($queryId)) {
			$sqlWhere .= ' AND data_local.snmp_query_id = ?';
			$params[]  = (int) $queryId;
		} else {
			$out->fail("ERROR: You must specify either a query_id or 'all' to proceed.");

			return 1;
		}

		$dataQueries = db_fetch_assoc_prepared(
			"SELECT data_local.host_id, data_local.snmp_query_id,
				data_local.data_template_id, data_local.snmp_index, data_template_data.local_data_id, data_template_data.data_input_id,
				data_template_data.id AS data_template_data_id, data_input_data.data_input_field_id, data_input_data.value
			FROM data_local
			LEFT JOIN data_template_data
			ON data_local.id = data_template_data.local_data_id
			LEFT JOIN data_input_fields
			ON data_template_data.data_input_id = data_input_fields.data_input_id
			LEFT JOIN data_input_data
			ON data_template_data.id = data_input_data.data_template_data_id
			AND data_input_fields.id = data_input_data.data_input_field_id
			$sqlWhere",
			$params
		);

		$out->warn('WARNING: Do not interrupt this script.  Reordering can take quite some time');

		if ($debug) {
			$out->line("DEBUG: There are '" . cacti_sizeof($dataQueries) . "' data query index items to run");
		}

		$i = 1;

		if (cacti_sizeof($dataQueries) > 0) {
			foreach ($dataQueries as $dataQuery) {
				if (!$debug) {
					$out->line('.');
				}

				update_data_query_sort_cache((int) $dataQuery['host_id'], (int) $dataQuery['snmp_query_id']);
				$dataQuery['snmp_index_on']       = get_best_data_query_index_type((int) $dataQuery['host_id'], (int) $dataQuery['snmp_query_id']);
				$dataQuery['snmp_query_graph_id'] = $dataQuery['value'];

				if ($debug) {
					$out->line(
						"DEBUG: Data Query #'" . $i . "' host: '" . $dataQuery['host_id'] .
						"' SNMP Query Id: '" . $dataQuery['snmp_query_id'] .
						"' Index: " . $dataQuery['snmp_index'] .
						"' Index On: " . $dataQuery['snmp_index_on']
					);
				}

				update_snmp_index_order($dataQuery);
				$i++;
			}
		}

		return 0;
	}
}
