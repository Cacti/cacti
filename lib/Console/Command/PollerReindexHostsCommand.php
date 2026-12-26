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
use Cacti\Console\Exception\Interrupted;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/poller_reindex_hosts.php (poller:reindex).
 */
final class PollerReindexHostsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Reindex hosts Tool, Version %s %s';

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'poller:reindex',
			Text::__('Reindex Cacti device data queries in parallel.'),
			aliases: ['poller_reindex_hosts'],
			stopOn: defined('SIGTERM') && defined('SIGINT') ? [SIGTERM, SIGINT] : [],
			parameters: [
				new Setting('id', Text::__("Host ID or 'all' to reindex all hosts."), 'ID|all', '0'),
				new Setting('qid', Text::__("Data Query ID or 'all'."), 'ID|all', '0'),
				new Setting('host-descr', Text::__('Filter hosts by description SQL LIKE pattern.'), 'DESC', ''),
				new Setting('type', Text::__('Process role: rmaster or child.'), 'TYPE', 'rmaster'),
				new Setting('threads', Text::__('Number of worker threads.'), 'N', ''),
				new Setting('child', Text::__('Child thread ID.'), 'ID', '0'),
				new Flag('force', Text::__('Force Graph and Data Source Suggested Name re-mapping.')),
				CommandOptions::debug(),
				CommandOptions::version(),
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
		require_once CACTI_PATH_LIBRARY . '/api_tree.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/snmp.php';
		require_once CACTI_PATH_LIBRARY . '/sort.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		ini_set('max_execution_time', '0');
		ini_set('memory_limit', '-1');

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$idRaw      = trim((string) $in->setting('id'));
		$qidRaw     = trim((string) $in->setting('qid'));
		$hostDescr  = (string) $in->setting('host-descr');
		$type       = (string) $in->setting('type');
		$threadsRaw = trim((string) $in->setting('threads'));
		$threadId   = (int) $in->setting('child');
		$forcerun   = $in->flag('force');
		$debug      = $in->flag('debug');

		$threads = detect_cpu_cores();

		if ($threads <= 0) {
			$threads = 2;
		}

		if ($threadsRaw !== '') {
			if (!is_numeric($threadsRaw) || (int) $threadsRaw <= 0) {
				$out->fail("ERROR: You must supply a valid Number of Treads or skip this parameter for default value ($threads)");

				return 1;
			}

			$threads = (int) $threadsRaw;
		}

		if (cacti_strtolower($idRaw) === 'all') {
			$hostId = -1;
		} elseif (is_numeric($idRaw) && (int) $idRaw >= 0) {
			$hostId = (int) $idRaw;
		} else {
			$out->fail('ERROR: You must supply a valid Device ID to run this script!');

			return 1;
		}

		if (cacti_strtolower($qidRaw) === 'all') {
			$queryId = -1;
		} elseif (is_numeric($qidRaw) && (int) $qidRaw >= 0) {
			$queryId = (int) $qidRaw;
		} else {
			$out->fail('ERROR: You must supply a valid Query ID to run this script!');

			return 1;
		}

		$sqlWhere = 'WHERE IFNULL(TRIM(s.disabled),"") != "on" AND IFNULL(TRIM(h.disabled),"") != "on"';
		$params   = [];

		if ($hostId > 0) {
			$sqlWhere .= ' AND host_id = ?';
			$params[]  = $hostId;
		}

		if ($queryId > 0) {
			$sqlWhere .= ' AND hsq.snmp_query_id = ?';
			$params[]  = $queryId;
		}

		if ($hostDescr !== '') {
			$sqlWhere .= ' AND h.description LIKE ?';
			$params[]  = '%' . $hostDescr . '%';
		}

		$rows = (int) db_fetch_cell_prepared(
			"SELECT COUNT(*) FROM host_snmp_query hsq INNER JOIN host h ON h.id = hsq.host_id LEFT JOIN sites s ON s.id = h.site_id $sqlWhere",
			$params
		);

		$out->warn('WARNING: Do not interrupt this script.  Reindexing can take quite some time');

		if ($debug) {
			$out->line('REINDEX: There are ' . $rows . ' data queries to run');
		}

		if ($type === 'rmaster') {
			cacti_log('Poller reindex hosts process started', true, 'REINDEX');
		}

		// --force runs beside a registered reindex. The cleanup below names this pid, so it leaves that one alone.
		if (!register_process_start('reindex', $type, $threadId, 86400) && !$forcerun) {
			return 0;
		}

		try {
			if ($type === 'rmaster') {
				$this->masterHandler($rows, $forcerun, $hostId, $queryId, $hostDescr, $threads, $debug, $out);
				cacti_log('Poller reindex hosts process finished', true, 'REINDEX');
			} elseif ($type === 'child') {
				$dsPerProcess = (int) ceil($rows / $threads);
				$offset       = max(0, ($threadId - 1) * $dsPerProcess);
				$dataQueries  = db_fetch_assoc_prepared(
					"SELECT h.description, h.hostname, hsq.host_id, hsq.snmp_query_id
					FROM host_snmp_query hsq
					INNER JOIN host h ON h.id = hsq.host_id
					LEFT JOIN sites s ON s.id = h.site_id
					$sqlWhere
					ORDER BY h.id LIMIT $offset, $dsPerProcess",
					$params
				);

				if (is_array($dataQueries)) {
					foreach ($dataQueries as $dq) {
						run_data_query((int) $dq['host_id'], (int) $dq['snmp_query_id'], false, $forcerun);
					}
				}
			}
		} catch (Interrupted $interrupted) {
			if ($type === 'rmaster') {
				$this->stopChildren();
			}

			throw $interrupted;
		} finally {
			unregister_process('reindex', $type, $threadId, (int) getmypid());
		}

		return 0;
	}

	private function stopChildren(): void {
		$children = db_fetch_assoc_prepared(
			'SELECT * FROM processes WHERE tasktype = "reindex" AND taskname = "child" AND pid != ?',
			[getmypid()]
		);

		if (!is_array($children)) {
			return;
		}

		foreach (cacti_process_registry_local_rows($children) as $child) {
			$pid = (int) $child['pid'];

			if (cacti_process_still_running($pid)) {
				cacti_process_kill($pid, SIGTERM, 'REINDEX');
			}

			unregister_process('reindex', 'child', $child['taskid'], $pid);
		}
	}

	/** @return list<string> */
	private function childFilters(int $hostId, int $queryId, string $hostDescr, bool $debug, bool $force): array {
		$args = [];

		if ($debug) {
			$args[] = '--debug';
		}

		if ($hostId > 0) {
			$args[] = "--id=$hostId";
		}

		if ($queryId > 0) {
			$args[] = "--qid=$queryId";
		}

		if ($hostDescr !== '') {
			$args[] = "--host-descr=$hostDescr";
		}

		if ($force) {
			$args[] = '--force';
		}

		return $args;
	}

	private function masterHandler(
		int $rows,
		bool $forcerun,
		int $hostId,
		int $queryId,
		string $hostDescr,
		int $threads,
		bool $debug,
		CommandConsole $out,
	): void {
		if ($rows === 0) {
			$out->warn('WARNING: There are no data sources to process');

			return;
		}

		$dsPerProcess = (int) ceil($rows / $threads);
		$out->line("There are $rows data queries, $threads threads and $dsPerProcess data sources to process per thread");

		$filters   = $this->childFilters($hostId, $queryId, $hostDescr, $debug, $forcerun);
		$phpBinary = (string) read_config_option('path_php_binary');
		$done      = 0;

		for ($threadId = 1; $done < $rows; $threadId++) {
			if ($debug) {
				$out->line("REINDEX: Launching Process ID $threadId");
			}

			$args = [CACTI_PATH_CLI . '/poller_reindex_hosts.php', '--type=child', "--threads=$threads", "--child=$threadId"];
			exec_background($phpBinary, array_merge($args, $filters));

			$done += $dsPerProcess;
		}

		$starting = true;

		while (true) {
			if ($starting) {
				sleep(5);
				$starting = false;
			}

			cacti_process_registry_retire_expired_foreign('reindex', 'child');
			$running = (int) db_fetch_cell('SELECT COUNT(*) FROM processes WHERE tasktype = "reindex" AND taskname = "child"');

			if ($running > 0) {
				sleep(2);
			} else {
				break;
			}
		}
	}

	#[\Override]
	protected function readVersion(string $root): string {
		if (defined('CACTI_VERSION')) {
			return (string) CACTI_VERSION;
		}

		return $this->fileVersion($root);
	}
}
