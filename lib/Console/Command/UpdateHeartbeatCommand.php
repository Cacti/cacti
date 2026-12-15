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

/**
 * Native replacement for cli/update_heartbeat.php (rrd:update-heartbeat).
 */
final class UpdateHeartbeatCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Update RRDfile Heartbeat Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'rrd:update-heartbeat',
			Text::__('Update RRDfile heartbeats and matching Cacti database records.'),
			'update_heartbeat',
			[
				new Setting('new-heartbeat', Text::__('New heartbeat in seconds.'), 'SECONDS', ''),
				new Setting('prev-heartbeat', Text::__('Only update data sources with this heartbeat.'), 'SECONDS', ''),
				new Setting('data-template-id', Text::__('Only update data sources using this template ID.'), 'ID', ''),
				new Flag('list-data-templates', Text::__('List all Data Templates.')),
				new Flag('list-heartbeats', Text::__('List all supported heartbeats.')),
				new Flag('list-profiles', Text::__('List all Data Source Profiles and heartbeats.')),
				new Flag('force', Text::__('Also update impacted Data Source Profile heartbeats.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, Console $out, string $root): int {
		CactiBootstrap::bootCli($root);
		ini_set('max_execution_time', '0');

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		global $heartbeats;

		if ($in->flag('list-data-templates')) {
			$dataTemplates = db_fetch_assoc('SELECT id, name FROM data_template ORDER BY id');

			if (is_array($dataTemplates) && cacti_sizeof($dataTemplates)) {
				$out->line('ID       Data Template Name');
				$out->line('------   ----------------------');

				foreach ($dataTemplates as $dt) {
					$out->line(sprintf('%-6s   %-25s', $dt['id'], $dt['name']));
				}
			} else {
				$out->warn('WARNING: No Data Templates found!');
			}

			return 0;
		}

		if ($in->flag('list-heartbeats')) {
			if (cacti_sizeof($heartbeats)) {
				$out->line('Heartbeat   Heartbeat Name');
				$out->line('---------   --------------');

				foreach ($heartbeats as $index => $hb) {
					$out->line(sprintf('%-12s%-17s', $index, $hb));
				}

				$out->line('');
			} else {
				$out->warn('WARNING: No Heartbeats found!');
			}

			return 0;
		}

		if ($in->flag('list-profiles')) {
			$dspHeartbeats = db_fetch_assoc('SELECT name, heartbeat FROM data_source_profiles ORDER BY heartbeat');

			if (is_array($dspHeartbeats) && cacti_sizeof($dspHeartbeats)) {
				$out->line('Heartbeat   Data Source Profile');
				$out->line('---------   ----------------------');

				foreach ($dspHeartbeats as $hb) {
					$out->line(sprintf('%-12s%-25s', $hb['heartbeat'], $hb['name']));
				}
			} else {
				$out->warn('WARNING: No Data Source Profiles found!');
			}

			return 0;
		}

		$newHeartbeatRaw    = trim((string) $in->setting('new-heartbeat'));
		$prevHeartbeatRaw   = trim((string) $in->setting('prev-heartbeat'));
		$dataTemplateIdRaw  = trim((string) $in->setting('data-template-id'));
		$force              = $in->flag('force');
		$debug              = $in->flag('debug');
		$pollerInterval     = (float) read_poller_interval();

		if ($newHeartbeatRaw === '' || !is_numeric($newHeartbeatRaw) || (int) $newHeartbeatRaw < 0) {
			$out->fail("ERROR: Your New Heartbeat '$newHeartbeatRaw' must be greater or equal to zero.");

			return 1;
		}

		$newHeartbeat = (int) $newHeartbeatRaw;

		if ($pollerInterval * 2.0 > $newHeartbeat) {
			$out->fail(sprintf('ERROR: Your new heartbeat must be greater or equal than %.0f', $pollerInterval * 2));

			return 1;
		}

		if (!array_key_exists($newHeartbeat, $heartbeats)) {
			$out->fail("ERROR: Your New Heartbeat '$newHeartbeat' is not a supported Heartbeat.  Use --list-heartbeats to see the list.");

			return 1;
		}

		$sqlWhere       = '';
		$sqlParams      = [];
		$dataTemplateId = 0;

		if ($dataTemplateIdRaw !== '') {
			if (!is_numeric($dataTemplateIdRaw) || (int) $dataTemplateIdRaw <= 0) {
				$out->fail("ERROR: Your Data Template ID '$dataTemplateIdRaw' is invalid");

				return 1;
			}

			$dataTemplateId = (int) $dataTemplateIdRaw;
			$sqlParams[]    = $dataTemplateId;
			$sqlWhere       = ' AND dtd.data_template_id = ?';
		}

		if ($prevHeartbeatRaw !== '') {
			if (is_numeric($prevHeartbeatRaw) && (int) $prevHeartbeatRaw >= 0) {
				$sqlWhere .= ' AND dtr.rrd_heartbeat = ?';
				$sqlParams[] = (int) $prevHeartbeatRaw;
			} else {
				$out->fail("ERROR: Your Previous Heartbeat '$prevHeartbeatRaw' must be greater or equal to zero");

				return 1;
			}
		}

		$rrdfiles = db_fetch_assoc_prepared(
			"SELECT dtr.local_data_id, dtd.name_cache, dt.name,
				REPLACE(dtd.data_source_path, '<path_rra>', ?) AS rrd,
				dtr.rrd_heartbeat, GROUP_CONCAT(DISTINCT dtr.data_source_name) AS data_sources
			FROM data_template_data AS dtd
			INNER JOIN data_template AS dt ON dtd.data_template_id = dt.id
			INNER JOIN data_template_rrd AS dtr ON dtd.local_data_id = dtr.local_data_id
			WHERE dtd.local_data_id > 0
			$sqlWhere
			GROUP BY dtd.local_data_id",
			array_merge([CACTI_PATH_RRA], $sqlParams)
		);

		$profileIds = db_fetch_assoc_prepared(
			"SELECT DISTINCT dsp.id, dsp.heartbeat, dsp.name
			FROM data_template_data AS dtd
			INNER JOIN data_template_rrd AS dtr ON dtd.local_data_id = dtr.local_data_id
			INNER JOIN data_source_profiles AS dsp ON dsp.id = dtd.data_source_profile_id
			WHERE dtd.local_data_id > 0
			$sqlWhere",
			$sqlParams
		);

		if (!is_array($profileIds) || cacti_sizeof($profileIds) === 0) {
			$out->fail('ERROR: Not RRDfiles found that match your --prev-heartbeat or --data-template-id setting');

			return 1;
		}

		$rrdList         = is_array($rrdfiles) ? $rrdfiles : [];
		$totalHeartbeats = array_rekey($rrdList, 'rrd_heartbeat', 'rrd_heartbeat');

		$out->line(sprintf('There %s %s Data Source Pro%s Impacted by this change.', cacti_sizeof($profileIds) > 1 ? 'are' : 'is', cacti_sizeof($profileIds), cacti_sizeof($profileIds) > 1 ? 'iles' : 'ile'));
		$out->line('Current Data Source Profile Heartbeats found are: ' . implode(', ', $totalHeartbeats));
		$out->line(sprintf('There will be %s RRDfiles updated as a result of this command.', cacti_sizeof($rrdList)));

		if (!$force) {
			$mismatch = false;

			foreach ($profileIds as $pid) {
				if ((int) $pid['heartbeat'] !== $newHeartbeat) {
					$out->fail(sprintf("ERROR: Data Source Profile '%s' has a heartbeat of %s which does not match %s. Use --force to update.", $pid['name'], $pid['heartbeat'], $newHeartbeat));
					$mismatch = true;
				}
			}

			if ($mismatch) {
				return 1;
			}
		} else {
			$out->line('This is a forced run, impacted Data Source Profiles will have their Heartbeats updated as well');
		}

		$rrdtoolBin = (string) read_config_option('path_rrdtool');

		if ($rrdtoolBin === '') {
			$rrdtoolBin = 'rrdtool';
		}

		$i = 0;

		foreach ($rrdList as $f) {
			$rrdPath = (string) $f['rrd'];

			if (file_exists($rrdPath)) {
				$command = cacti_escapeshellcmd($rrdtoolBin) . ' tune ' . cacti_escapeshellarg($rrdPath);

				foreach (explode(',', (string) $f['data_sources']) as $ds) {
					$command .= ' --heartbeat ' . cacti_escapeshellarg($ds . ':' . $newHeartbeat);
				}

				if ($debug) {
					$out->line("DEBUG: The RRDtool command is '$command'");
				}

				$output     = [];
				$returnCode = 0;
				exec($command, $output, $returnCode);

				if ($returnCode !== 0) {
					$out->warn('Warning Error Occurred: ' . implode(', ', $output));
				} else {
					db_execute_prepared(
						'UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE local_data_id = ?',
						[$newHeartbeat, $f['local_data_id']]
					);
				}
			} else {
				$out->warn("WARNING: RRDfile '$rrdPath' does not exist!");
			}

			$i++;

			if ($i % 100 === 0) {
				$out->line("Processed $i RRDfiles");
			}
		}

		$out->result("Processed a Total of $i RRDfiles");

		if ($dataTemplateId > 0) {
			db_execute_prepared(
				'UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE local_data_id = 0 AND data_template_id = ?',
				[$newHeartbeat, $dataTemplateId]
			);
		}

		if ($force) {
			foreach ($profileIds as $pid) {
				db_execute_prepared('UPDATE data_source_profiles SET heartbeat = ? WHERE id = ?', [$newHeartbeat, $pid['id']]);
			}

			if ($dataTemplateId > 0) {
				db_execute_prepared(
					'UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE local_data_id = 0 AND data_template_id = ?',
					[$newHeartbeat, $dataTemplateId]
				);
			} else {
				db_execute_prepared('UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE local_data_id = 0', [$newHeartbeat]);
			}
		}

		return 0;
	}
}
