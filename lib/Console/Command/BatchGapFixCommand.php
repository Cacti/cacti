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
 * Native replacement for cli/batchgapfix.php (rrd:batch-gap-fix).
 */
final class BatchGapFixCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Batch Graph Gap Fill Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:batch-gap-fix',
			Text::__('Fill gaps in RRDfiles across a time range using parallel workers.'),
			'batchgapfix',
			[
				new Setting('start', Text::__('Start datetime (YYYY-MM-DD HH:MM:SS).'), 'DATETIME', ''),
				new Setting('end', Text::__('End datetime (YYYY-MM-DD HH:MM:SS).'), 'DATETIME', ''),
				new Setting('threads', Text::__('Number of parallel threads (1..40).'), 'N', ''),
				new Setting('method', Text::__('Gap fill method: fill or float.'), 'METHOD', 'fill'),
				new Setting('avgnan', Text::__('Replacement value: last or avg.'), 'TYPE', 'last'),
				new Setting('host-ids', Text::__('Comma-delimited list of Device IDs.'), 'IDS', ''),
				new Setting('child', Text::__('Child thread index (internal).'), 'N', '0'),
				new Flag('force', Text::__('Kill any running batch gap fill and restart.'), ['f']),
				CommandOptions::debug(),
			],
			stopOn: defined('SIGTERM') && defined('SIGINT') ? [SIGTERM, SIGINT] : []
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/poller.php';

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		ini_set('memory_limit', '-1');
		ini_set('max_execution_time', '0');

		$startRaw   = trim((string) $in->setting('start'));
		$endRaw     = trim((string) $in->setting('end'));
		$startTime  = $startRaw !== '' ? strtotime($startRaw) : false;
		$endTime    = $endRaw !== '' ? strtotime($endRaw) : false;
		$method     = (string) $in->setting('method');
		$avgnan     = (string) $in->setting('avgnan');
		$hostIdsRaw = trim((string) $in->setting('host-ids'));
		$child      = (int) $in->setting('child');
		$force      = $in->flag('force');
		$debug      = $in->flag('debug');
		$phpBin     = (string) read_config_option('path_php_binary');

		$threadsRaw = trim((string) $in->setting('threads'));
		$threads    = $threadsRaw !== '' ? (int) $threadsRaw : max(2, detect_cpu_cores());

		if ($endTime === false || $startTime === false) {
			$out->fail("FATAL: You must provide both --start and an --end dates using 'YYYY-MM-DD HH:MM:SS' format!");

			return 1;
		}

		if ($endTime < $startTime) {
			$out->fail('FATAL: End Time is less than start time!');

			return 1;
		}

		if ($endTime < 0 || $startTime < 0 || $startTime < strtotime('2019-01-01')) {
			$out->fail('FATAL: Start Time is less than 2019-01-01!.');

			return 1;
		}

		if ($method !== 'fill' && $method !== 'float') {
			$out->fail("FATAL: Invalid --method value.  Options are 'fill' and 'float'.");

			return 1;
		}

		if ($avgnan !== 'last' && $avgnan !== 'avg') {
			$out->fail("FATAL: Invalid --avgnan value.  Options are 'last' and 'avg'.");

			return 1;
		}

		if ($threads <= 0 || $threads > 40) {
			$out->fail('FATAL: Invalid --threads value.  Threads can be from 1 to 40 inclusive.');

			return 1;
		}

		$params   = [];
		$sqlWhere = 'WHERE dtd.data_source_path IS NOT NULL';

		if ($hostIdsRaw !== '') {
			$hostIds = explode(',', $hostIdsRaw);

			foreach ($hostIds as $id) {
				if (!is_numeric($id)) {
					$out->fail('FATAL: The list of --host-ids must be a comma delimited list of numeric Cacti host_ids!');

					return 1;
				}
			}

			$placeholders = implode(',', array_fill(0, count($hostIds), '?'));
			$sqlWhere .= " AND gl.host_id IN($placeholders)";
			$params       = array_map('intval', $hostIds);
		}

		$startDate = date('Y-m-d H:i:s', $startTime);
		$endDate   = date('Y-m-d H:i:s', $endTime);

		if ($child === 0) {
			return $this->runMaster($sqlWhere, $params, $threads, $startDate, $endDate, $method, $avgnan, $force, $debug, $phpBin, $out);
		}

		return $this->runChild($child, $startDate, $endDate, $method, $avgnan, $debug, $phpBin, $out);
	}

	/**
	 * @param list<int> $params
	 */
	private function runMaster(
		string $sqlWhere,
		array $params,
		int $threads,
		string $startDate,
		string $endDate,
		string $method,
		string $avgnan,
		bool $force,
		bool $debug,
		string $phpBin,
		CommandConsole $out,
	): int {
		if ($force) {
			$out->line('NOTE: Looking for and killing running processes.');

			$running = db_fetch_assoc('SELECT * FROM processes WHERE tasktype = "batchgapfix"');

			if (is_array($running) && cacti_sizeof($running) > 0) {
				$out->line('NOTE: Found ' . cacti_sizeof($running) . ' running processes found.');

				foreach (cacti_process_registry_local_rows($running) as $r) {
					if (cacti_process_still_running((int) $r['pid'])) {
						$out->line("NOTE: Process with PID: {$r['pid']} being killed.");
						cacti_process_kill((int) $r['pid'], SIGTERM, 'SYSTEM');
					} else {
						$out->line("NOTE: Process with PID: {$r['pid']} is no longer the registered process.");
					}
				}

				db_execute('DELETE FROM processes WHERE tasktype = "batchgapfix"');
			} else {
				$out->line('NOTE: No running processes found.');
			}
		}

		if (!register_process_start('batchgapfix', 'master', 0, 250000)) {
			$out->fail('FATAL: Detected an already running process.  Use --force to override');

			return 1;
		}

		try {
			return $this->fillGaps($sqlWhere, $params, $threads, $startDate, $endDate, $method, $avgnan, $force, $debug, $phpBin, $out);
		} catch (Interrupted $interrupted) {
			db_execute('TRUNCATE TABLE graph_local_spikekill');

			throw $interrupted;
		} finally {
			unregister_process('batchgapfix', 'master', 0);
		}
	}

	/**
	 * Share the RRDfiles among the workers and wait for them.
	 *
	 * @param list<int> $params
	 */
	private function fillGaps(
		string $sqlWhere,
		array $params,
		int $threads,
		string $startDate,
		string $endDate,
		string $method,
		string $avgnan,
		bool $force,
		bool $debug,
		string $phpBin,
		CommandConsole $out,
	): int {
		if (db_table_exists('graph_local_spikekill')) {
			$running = (int) db_fetch_cell('SELECT COUNT(*) FROM graph_local_spikekill WHERE ended = "0000-00-00"');

			if ($running > 0 && !$force) {
				$out->fail('FATAL: You have requested a start run, and a run appears to be already running');
				$out->hint('FATAL: Check that no processes are running and use the --force option to override.');

				return 1;
			}

			db_execute('TRUNCATE TABLE graph_local_spikekill');
		} else {
			db_execute('CREATE TABLE graph_local_spikekill (
				id INT(10) unsigned NOT NULL auto_increment,
				local_graph_id INT(10) unsigned NOT NULL default "0",
				data_source_path varchar(255) NOT NULL default "0",
				child INT(10) unsigned NOT NULL default "0",
				exit_code INT(10) unsigned NOT NULL default "0",
				started TIMESTAMP NOT NULL default "0000-00-00",
				ended TIMESTAMP NOT NULL default "0000-00-00",
				PRIMARY KEY (id),
				KEY child (child),
				KEY ended (ended))
				ENGINE=MEMORY
				COMMENT="Holds batch spike fill database"');
		}

		db_execute_prepared(
			"INSERT INTO graph_local_spikekill (local_graph_id, data_source_path)
			SELECT DISTINCT gl.id, dtd.data_source_path
			FROM graph_local AS gl
			INNER JOIN graph_templates_item AS gti ON gl.id = gti.local_graph_id
			INNER JOIN data_template_rrd AS dtr ON gti.task_item_id = dtr.id
			INNER JOIN data_template_data AS dtd ON dtd.id = dtr.local_data_id
			$sqlWhere",
			$params
		);

		$rrdfiles = db_affected_rows();
		db_execute_prepared('UPDATE graph_local_spikekill SET data_source_path = REPLACE(data_source_path, "<path_rra>", ?)', [CACTI_PATH_RRA]);
		$out->line("NOTE: There are $rrdfiles RRDfiles that will be checked for gaps and fixed");

		$rrdsPerThread = (int) ceil($rrdfiles / $threads);

		for ($i = 1; $i <= $threads; $i++) {
			db_execute_prepared("UPDATE graph_local_spikekill SET child = ? WHERE child = 0 LIMIT $rrdsPerThread", [$i]);
		}

		$out->line(sprintf('NOTE: %s, Database primed for batch gap fill.', date('H:i:s')));

		for ($i = 1; $i <= $threads; $i++) {
			$args = [
				CACTI_PATH_CLI . '/batchgapfix.php',
				'--start=' . $startDate,
				'--end=' . $endDate,
				'--method=' . $method,
				'--avgnan=' . $avgnan,
				'--child=' . $i,
			];

			if ($force) {
				$args[] = '--force';
			}

			if ($debug) {
				$args[] = '--debug';
			}

			$out->line(sprintf('NOTE: %s, Exec in Background: %s %s', date('H:i:s'), $phpBin, implode(' ', $args)));
			exec_background($phpBin, $args);
		}

		$start = microtime(true);

		while (true) {
			sleep(1);
			$notFinished = (int) db_fetch_cell('SELECT COUNT(*) FROM graph_local_spikekill WHERE ended = "0000-00-00"');
			$elapsed     = max(0.001, microtime(true) - $start);
			$rate        = ($rrdfiles - $notFinished) / $elapsed;

			if ($notFinished <= 0) {
				$out->result(sprintf('NOTE: All RRDfiles processed.  Total Time was %.2f seconds.', $elapsed));

				break;
			}

			$now = date('H:i:s');
			$out->line(sprintf('NOTE: %s, Status %s of %s RRDfiles processed. Total Time is %.0f.', $now, number_format($rrdfiles - $notFinished), number_format($rrdfiles), $elapsed));
			$out->line(sprintf(
				'NOTE: %s, Processing Rate: %s RRDfiles per/second, Estimated Complete in: %s seconds, Sleeping 1 seconds.',
				$now,
				round($rate, 2),
				$rate > 0 ? round($rrdfiles / $rate) : 'unknown'
			));
		}

		$succeeded = (int) db_fetch_cell('SELECT COUNT(*) FROM graph_local_spikekill WHERE exit_code = 0');
		$failed    = (int) db_fetch_cell('SELECT COUNT(*) FROM graph_local_spikekill WHERE exit_code != 0');

		cacti_log(sprintf(
			'BATCHFIX STATS: Time:%s, RRDfiles:%s, Threads:%s, Rate:%s, Succeeded:%s, Failed:%s',
			round($elapsed, 2),
			$rrdfiles,
			$threads,
			round($rate, 2),
			$succeeded,
			$failed
		), false, 'SYSTEM');

		db_execute('TRUNCATE TABLE graph_local_spikekill');

		return 0;
	}

	private function runChild(
		int $child,
		string $startDate,
		string $endDate,
		string $method,
		string $avgnan,
		bool $debug,
		string $phpBin,
		CommandConsole $out,
	): int {
		if (!register_process_start('batchgapfix', 'child', $child, 250000)) {
			$out->fail('FATAL: Detected an already running process.  Use --force to override');

			return 1;
		}

		try {
			$rrdfiles = db_fetch_assoc_prepared('SELECT * FROM graph_local_spikekill WHERE child = ?', [$child]);

			$start     = microtime(true);
			$succeeded = 0;
			$failed    = 0;

			if (is_array($rrdfiles)) {
				foreach ($rrdfiles as $rrdfile) {
					$output    = [];
					$returnVar = 0;
					$command   = sprintf(
						'%s -q %s --rrdfile=%s --outlier-start=%s --outlier-end=%s --method=%s --avgnan=%s',
						cacti_escapeshellcmd($phpBin),
						cacti_escapeshellarg(CACTI_PATH_CLI . '/removespikes.php'),
						cacti_escapeshellarg((string) $rrdfile['data_source_path']),
						cacti_escapeshellarg($startDate),
						cacti_escapeshellarg($endDate),
						cacti_escapeshellarg($method),
						cacti_escapeshellarg($avgnan)
					);

					db_execute_prepared('UPDATE graph_local_spikekill SET started = NOW() WHERE id = ?', [$rrdfile['id']]);

					if ($debug) {
						$out->line("DEBUG: NOTE: Running command: $command");
					}

					exec($command, $output, $returnVar);
					db_execute_prepared('UPDATE graph_local_spikekill SET ended = NOW(), exit_code = ? WHERE id = ?', [$returnVar, $rrdfile['id']]);

					if ($returnVar === 0) {
						$out->line("SUCCESS: Gap Fills for RRDfile:{$rrdfile['data_source_path']}");
						$succeeded++;
					} else {
						$out->line("FAILED:  Gap Fills failed for RRDfile:{$rrdfile['data_source_path']}");
						$failed++;
					}
				}
			}

			$elapsed = round(microtime(true) - $start, 2);
			$out->line("NOTE: Batch Fill Process Ended in $elapsed seconds.  Succeeded:$succeeded, Failed:$failed");
			cacti_log(sprintf(
				'BATCHFIX CHILD STATS: Time:%s, Thread:%s, RRDfiles:%s, Succeeded:%s, Failed:%s',
				$elapsed,
				$child,
				cacti_sizeof($rrdfiles),
				$succeeded,
				$failed
			), false, 'SYSTEM');
		} finally {
			unregister_process('batchgapfix', 'child', $child);
		}

		return 0;
	}
}
