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
 * Native replacement for cli/add_data_query.php (data-query:add).
 */
final class AddDataQueryCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Data Query Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'data-query:add',
			Text::__('Associate a Data Query with a Cacti host. If already associated using the same reindex method, the command reports an error and changes nothing. Otherwise the method is updated and the data query is reindexed.'),
			'add_data_query',
			[
				CommandOptions::hostId(),
				new Setting('data-query-id', Text::__('Numerical ID of the Data Query to add.'), 'ID', ''),
				new Setting('reindex-method', Text::__('Reindex method: 0|none, 1|uptime, 2|index, or 3|fields.'), 'METHOD', ''),
				CommandOptions::listHosts(),
				new Flag('list-data-queries', Text::__('List existing Data Queries.')),
				CommandOptions::quietOutput(),
				CommandOptions::debugOutput(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// add_data_query.php printed its help when it was given nothing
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

		global $reindex_types;

		$quietMode = $in->flag('quiet');

		if ($in->flag('list-hosts')) {
			displayHosts(getHosts(), $quietMode);

			return 0;
		}

		if ($in->flag('list-data-queries')) {
			displaySNMPQueries(getSNMPQueries(), $quietMode);

			return 0;
		}

		$hostIdRaw       = trim((string) $in->setting('host-id'));
		$dataQueryIdRaw  = trim((string) $in->setting('data-query-id'));
		$reindexRaw      = trim((string) $in->setting('reindex-method'));

		if ($hostIdRaw === '' || !is_numeric($hostIdRaw)) {
			$out->fail('ERROR: You must supply a valid host-id for all hosts!');

			return 1;
		}

		if ($dataQueryIdRaw === '' || !is_numeric($dataQueryIdRaw)) {
			$out->fail('ERROR: You must supply a valid data-query-id for all hosts!');

			return 1;
		}

		$reindexMethod = $this->parseReindexMethod($reindexRaw);

		if ($reindexMethod === null) {
			$out->fail('ERROR: You must supply a valid reindex method for all hosts!');

			return 1;
		}

		$hostId      = (int) $hostIdRaw;
		$dataQueryId = (int) $dataQueryIdRaw;

		$hostName = db_fetch_cell_prepared('SELECT hostname FROM host WHERE id = ?', [$hostId]);

		if ($hostName === false || $hostName === null) {
			$out->fail("ERROR: Unknown Host Id ($hostId)");

			return 1;
		}

		$dataQueryName = db_fetch_cell_prepared('SELECT name FROM snmp_query WHERE id = ?', [$dataQueryId]);

		if ($dataQueryName === false || $dataQueryName === null) {
			$out->fail("ERROR: Unknown Data Query Id ($dataQueryId)");

			return 1;
		}

		$existsAlready = db_fetch_cell_prepared(
			'SELECT host_id FROM host_snmp_query WHERE host_id = ? AND snmp_query_id = ? AND reindex_method = ?',
			[$hostId, $dataQueryId, $reindexMethod]
		);

		if ($existsAlready !== false && (int) $existsAlready > 0) {
			$out->fail(sprintf(
				'ERROR: Data Query is already associated for host: (%d: %s) data query (%d: %s) reindex method (%d: %s)',
				$hostId,
				(string) $hostName,
				$dataQueryId,
				(string) $dataQueryName,
				$reindexMethod,
				(string) ($reindex_types[$reindexMethod] ?? '')
			));

			return 1;
		}

		$saved = db_execute_prepared(
			'REPLACE INTO host_snmp_query (host_id, snmp_query_id, reindex_method) VALUES (?, ?, ?)',
			[$hostId, $dataQueryId, $reindexMethod]
		);

		if ($saved !== false) {
			run_data_query($hostId, $dataQueryId);
		}

		if ($saved === false || is_error_message()) {
			$out->fail(sprintf(
				'ERROR: Failed to add this data query for host (%d: %s) data query (%d: %s) reindex method (%d: %s)',
				$hostId,
				(string) $hostName,
				$dataQueryId,
				(string) $dataQueryName,
				$reindexMethod,
				(string) ($reindex_types[$reindexMethod] ?? '')
			));

			return 1;
		}

		$out->result(sprintf(
			'Success - Host (%d: %s) data query (%d: %s) reindex method (%d: %s)',
			$hostId,
			(string) $hostName,
			$dataQueryId,
			(string) $dataQueryName,
			$reindexMethod,
			(string) ($reindex_types[$reindexMethod] ?? '')
		));

		return 0;
	}

	private function parseReindexMethod(string $value): ?int {
		if ($value === '') {
			return null;
		}

		if (is_numeric($value)) {
			$num = (int) $value;

			if ($num >= DATA_QUERY_AUTOINDEX_NONE && $num <= DATA_QUERY_AUTOINDEX_FIELD_VERIFICATION) {
				return $num;
			}

			return null;
		}

		return match (cacti_strtolower($value)) {
			'none'   => DATA_QUERY_AUTOINDEX_NONE,
			'uptime' => DATA_QUERY_AUTOINDEX_BACKWARDS_UPTIME,
			'index'  => DATA_QUERY_AUTOINDEX_INDEX_NUM_CHANGE,
			'fields' => DATA_QUERY_AUTOINDEX_FIELD_VERIFICATION,
			default  => null,
		};
	}
}
