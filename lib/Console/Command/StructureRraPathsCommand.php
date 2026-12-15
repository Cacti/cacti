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
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

require_once dirname(__DIR__, 2) . '/CactiPath.php';

/**
 * Native replacement for cli/structure_rra_paths.php (rrd:structure-paths).
 */
final class StructureRraPathsCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Structured Paths Creation Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:structure-paths',
			Text::__('Convert Cacti RRDfiles from legacy flat paths to structured RRA paths.'),
			'structure_rra_paths',
			[
				new Setting('host-id', Text::__('Limit restructuring to a single device ID.'), 'ID', ''),
				new Setting('host-template-id', Text::__('Limit restructuring to a device template ID.'), 'ID', ''),
				new Flag('proceed', Text::__('Confirm executing file moves and database updates.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, Console $out, string $root): int {
		CactiBootstrap::bootCli($root);

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		if ((int) read_config_option('storage_location') > 0) {
			$out->fail('FATAL: This utility is designed for local RRDfile storage and is not compatible with the RRDProxy.');

			return 1;
		}

		$hostIdRaw         = trim((string) $in->setting('host-id'));
		$hostTemplateIdRaw = trim((string) $in->setting('host-template-id'));
		$proceed           = $in->flag('proceed');

		if (read_config_option('boost_rrd_update_enable') !== 'on') {
			$out->fail("FATAL: Cacti's Performance Booster required to run this utility.");

			return 1;
		}

		$hostId         = 0;
		$hostTemplateId = 0;

		if ($hostIdRaw !== '') {
			if (!is_numeric($hostIdRaw) || (int) $hostIdRaw <= 0) {
				$out->fail('FATAL: When specifying a Device ID, you must pick on greater or equal than zero.');

				return 1;
			}

			$hostId = (int) $hostIdRaw;
		}

		if ($hostTemplateIdRaw !== '') {
			if (!is_numeric($hostTemplateIdRaw) || (int) $hostTemplateIdRaw <= 0) {
				$out->fail('FATAL: When specifying a Device Template ID, you must pick on greater or equal than zero.');

				return 1;
			}

			$hostTemplateId = (int) $hostTemplateIdRaw;
		}

		if (!$proceed) {
			$out->fail("FATAL: You Must Explicitly Instruct This Script to Proceed with the '--proceed' Option");

			return 1;
		}

		$start       = microtime(true);
		$baseRraPath = CACTI_PATH_RRA;
		$ownerId     = fileowner($baseRraPath);
		$groupId     = filegroup($baseRraPath);

		set_config_option('extended_paths', 'on');

		$pattern = (string) read_config_option('extended_paths_type');
		$maxdirs = (int) read_config_option('extended_paths_hashes');

		if ($maxdirs <= 0) {
			$maxdirs = 100;
		}

		if ($pattern === '' || $pattern === 'device') {
			$pattern1 = "CONCAT('<path_rra>/', host_id, '/', local_data_id, '.rrd') AS new_data_source_path,";
			$pattern2 = "REPLACE(CONCAT('<path_rra>/', '/', host_id, '/', local_data_id, '.rrd'), '<path_rra>', ?) AS new_rrd_path";
		} elseif ($pattern === 'device_dq') {
			$pattern1 = "CONCAT('<path_rra>/', host_id, '/', snmp_query_id, '/', local_data_id, '.rrd') AS new_data_source_path,";
			$pattern2 = "REPLACE(CONCAT('<path_rra>/', host_id, '/', snmp_query_id, '/', local_data_id, '.rrd'), '<path_rra>', ?) AS new_rrd_path";
		} elseif ($pattern === 'hash_device') {
			$pattern1 = "CONCAT('<path_rra>/', host_id % $maxdirs, '/', host_id, '/', local_data_id, '.rrd') AS new_data_source_path,";
			$pattern2 = "REPLACE(CONCAT('<path_rra>/', host_id % $maxdirs, '/', host_id, '/', local_data_id, '.rrd'), '<path_rra>', ?) AS new_rrd_path";
		} else {
			$pattern1 = "CONCAT('<path_rra>/', host_id % $maxdirs, '/', host_id, '/', snmp_query_id, '/', local_data_id, '.rrd') AS new_data_source_path,";
			$pattern2 = "REPLACE(CONCAT('<path_rra>/', host_id % $maxdirs, '/', host_id, '/', snmp_query_id, '/', local_data_id, '.rrd'), '<path_rra>', ?) AS new_rrd_path";
		}

		$sqlWhere  = '';
		$sqlParams = [$baseRraPath, $baseRraPath];

		if ($hostId > 0) {
			$sqlWhere    = ' AND h.id = ?';
			$sqlParams[] = $hostId;
		}

		if ($hostTemplateId > 0) {
			$sqlWhere .= ' AND h.host_template_id = ?';
			$sqlParams[] = $hostTemplateId;
		}

		$dataSources = db_fetch_assoc_prepared(
			"SELECT dtd.local_data_id, dl.host_id % $maxdirs AS hash_id,
				dl.host_id, dtd.data_source_path, dl.snmp_query_id, h.description,
				$pattern1
				REPLACE(data_source_path, '<path_rra>', ?) AS rrd_path,
				$pattern2
			FROM data_template_data AS dtd
			INNER JOIN data_local AS dl ON dl.id = dtd.local_data_id
			INNER JOIN host AS h ON h.id = dl.host_id
			WHERE 1=1 $sqlWhere",
			$sqlParams
		);

		$totalCount = is_array($dataSources) ? cacti_sizeof($dataSources) : 0;
		$doneCount  = 0;
		$warnCount  = 0;
		$skipCount  = 0;
		$started    = false;

		$out->line(sprintf('NOTE: Found:%s Data Sources.  Beginning Process', number_format($totalCount)));
		db_execute('TRUNCATE TABLE data_source_stats_command_cache');

		if (is_array($dataSources)) {
			foreach ($dataSources as $info) {
				if (($doneCount + $warnCount + $skipCount) % 100 === 0 && $started) {
					$out->line(sprintf('NOTE: Completed: %d of %d RRDfiles', $doneCount + $warnCount + $skipCount, $totalCount));
				}

				$started     = true;
				$newRrdPath  = (string) $info['new_rrd_path'];
				$newBasePath = dirname($newRrdPath);
				$oldRrdPath  = (string) $info['rrd_path'];
				$localDataId = (int) $info['local_data_id'];

				if (\CactiPath::startsAtRoot((string) $info['data_source_path'])
					&& str_ends_with(strtolower($oldRrdPath), '.rrd')
					&& !data_source_path_within_rra($oldRrdPath)) {
					$skipCount++;

					continue;
				}

				while (!db_fetch_cell_prepared('SELECT GET_LOCK(?, 1)', ['boost.single_ds.' . $localDataId])) {
					usleep(50000);
				}

				if (!is_dir($newBasePath)) {
					if (mkdir($newBasePath, 0775, true)) {
						if (CACTI_SERVER_OS !== 'win32' && $ownerId !== false && $groupId !== false) {
							if (!$this->recursiveChown($newBasePath, $ownerId) || !$this->recursiveChgrp($newBasePath, $groupId)) {
								$out->fail("FATAL: Could not Set Permissions for Directory '$newBasePath'");

								return 1;
							}
						}
					} else {
						$out->fail("FATAL: Could NOT Make New Directory '$newBasePath'");

						return 1;
					}
				}

				if (!file_exists($oldRrdPath)) {
					$altPath1 = $baseRraPath . '/' . cacti_strtolower(clean_up_file_name((string) $info['description'])) . '_' . $localDataId . '.rrd';
					$altPath2 = match ($pattern) {
						'', 'device'   => $baseRraPath . '/' . $info['host_id'] . '/' . $info['snmp_query_id'] . '/' . $localDataId . '.rrd',
						'device_dq'    => $baseRraPath . '/' . $info['host_id'] . '/' . $localDataId . '.rrd',
						'hash_device'  => $baseRraPath . '/' . $info['hash_id'] . '/' . $info['host_id'] . '/' . $localDataId . '.rrd',
						default        => $baseRraPath . '/' . $info['hash_id'] . '/' . $info['host_id'] . '/' . $info['snmp_query_id'] . '/' . $localDataId . '.rrd',
					};

					if (file_exists($altPath1)) {
						$oldRrdPath = $altPath1;
					} elseif (file_exists($altPath2)) {
						$oldRrdPath = $altPath2;
					} else {
						$warnCount++;
						$out->warn("Legacy RRA Path '$oldRrdPath' Does not exist, Skipping");
					}

					$this->updateDatabase($info);
				}

				if (file_exists($oldRrdPath) && (!data_source_path_within_rra($oldRrdPath) || strtolower(substr($oldRrdPath, -4)) !== '.rrd')) {
					$warnCount++;
					$out->warn("RRD Path '$oldRrdPath' is not an RRD file inside the RRA directory, Skipping");
					db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', ['boost.single_ds.' . $localDataId]);

					continue;
				}

				if (file_exists($oldRrdPath)) {
					if ($oldRrdPath !== $newRrdPath) {
						if (rename($oldRrdPath, $newRrdPath)) {
							$doneCount++;

							if (CACTI_SERVER_OS !== 'win32' && $ownerId !== false && $groupId !== false) {
								if (!$this->recursiveChown($newRrdPath, $ownerId) || !$this->recursiveChgrp($newRrdPath, $groupId)) {
									$out->fail("FATAL: Could not Set Permissions for File '$newRrdPath'");

									return 1;
								}
							}

							$this->updateDatabase($info);
						} else {
							$out->fail("FATAL: Could not Move RRD File '$oldRrdPath' to '$newRrdPath'");

							return 1;
						}
					} else {
						$skipCount++;
					}
				}

				db_fetch_cell_prepared('SELECT RELEASE_LOCK(?)', ['boost.single_ds.' . $localDataId]);
			}
		}

		$stats = sprintf('Time:%0.2f Renamed:%s Skipped:%s Warnings:%s', microtime(true) - $start, $doneCount, $skipCount, $warnCount);
		cacti_log("RRDSTRUCT STATS: $stats", false, 'SYSTEM');
		$out->result("NOTE: RRD Restructure Complete: $stats");

		return 0;
	}

	/**
	 * @param array<string, mixed> $info
	 */
	private function updateDatabase(array $info): void {
		db_execute_prepared(
			'UPDATE poller_item SET rrd_path = ? WHERE local_data_id = ?',
			[$info['new_rrd_path'], $info['local_data_id']]
		);
		db_execute_prepared(
			'UPDATE data_template_data SET data_source_path = ? WHERE local_data_id = ?',
			[$info['new_data_source_path'], $info['local_data_id']]
		);
	}

	private function recursiveChown(string $path, int $user): bool {
		$success = true;
		$items   = is_dir($path) ? glob(rtrim($path, '/') . '/*') : [];

		foreach ($items ?: [] as $item) {
			// A link can lead outside the RRA directory.
			if (is_link($item) || !$this->recursiveChown($item, $user)) {
				$success = false;
			}
		}

		return chown($path, $user) && $success;
	}

	private function recursiveChgrp(string $path, int $group): bool {
		$success = true;
		$items   = is_dir($path) ? glob(rtrim($path, '/') . '/*') : [];

		foreach ($items ?: [] as $item) {
			// A link can lead outside the RRA directory.
			if (is_link($item) || !$this->recursiveChgrp($item, $group)) {
				$success = false;
			}
		}

		return chgrp($path, $group) && $success;
	}
}
