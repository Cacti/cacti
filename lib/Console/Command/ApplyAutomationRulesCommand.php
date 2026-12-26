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
 * Native replacement for cli/apply_automation_rules.php (automation:apply-rules).
 */
final class ApplyAutomationRulesCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Apply Automation Rules Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'automation:apply-rules',
			Text::__('Execute Cacti automation rules for matching devices.'),
			'apply_automation_rules',
			[
				new Setting('ids', Text::__('Space-delimited list of device IDs.'), 'IDS', ''),
				new Setting('hostname', Text::__('SQL LIKE or regex pattern of device hostnames.'), 'PATTERN', ''),
				new Setting('description', Text::__('SQL LIKE or regex pattern of device descriptions.'), 'PATTERN', ''),
				new Flag('debug', Text::__('Provide verbose output during automation.'), ['d']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$idsRaw      = trim((string) $in->setting('ids'));
		$hostname    = (string) $in->setting('hostname');
		$description = (string) $in->setting('description');
		$ids         = $idsRaw === '' ? [] : preg_split('/\s+/', $idsRaw, -1, PREG_SPLIT_NO_EMPTY);

		if (!is_array($ids)) {
			$ids = [];
		}

		if ($ids === [] && $hostname === '' && $description === '') {
			$out->fail('You must specify either ids, a hostname or host description pattern');

			return 1;
		}

		$cleanIds = [];

		foreach ($ids as $id) {
			if (!is_numeric($id) || (int) $id <= 0) {
				$out->fail("Device id $id is not a valid device.  Can not continue.");

				return 1;
			}

			$cleanIds[] = (int) $id;
		}

		$this->bootCacti($root);

		global $debug;
		$debug = $in->flag('debug');

		$sql_where = '';

		if ($cleanIds !== []) {
			$sql_where = 'WHERE h.id IN (' . implode(',', $cleanIds) . ')';
		}

		if ($hostname !== '') {
			$sql_where .= ($sql_where !== '' ? ' AND ' : 'WHERE ') . '(';
			$regex      = validate_is_regex($hostname) === true;

			if ($regex) {
				$sql_where .= 'h.hostname RLIKE ' . db_qstr($hostname);
			}

			$sql_where .= ($regex ? ' OR ' : '') . 'h.hostname LIKE ' . db_qstr('%' . $hostname . '%') . ')';
		}

		if ($description !== '') {
			$sql_where .= ($sql_where !== '' ? ' AND ' : 'WHERE ') . '(';
			$regex      = validate_is_regex($description) === true;

			if ($regex) {
				$sql_where .= 'h.description RLIKE ' . db_qstr($description);
			}

			$sql_where .= ($regex ? ' OR ' : '') . 'h.description LIKE ' . db_qstr('%' . $description . '%') . ')';
		}

		$rows    = db_fetch_assoc('SELECT id FROM host AS h ' . $sql_where);
		$devices = is_array($rows) ? array_rekey($rows, 'id', 'id') : [];

		if (cacti_sizeof($devices)) {
			if ($debug) {
				$out->line('DEBUG: Found ' . cacti_sizeof($devices) . ' devices to run automation on');
			}

			foreach ($devices as $device_id) {
				if ($debug) {
					$out->line('DEBUG: Running automation for Device ID ' . $device_id);
				}

				cacti_log('NOTE: Running CLI based Batch Automation on Device[' . $device_id . ']', false, 'AUTOM8');
				automation_update_device((int) $device_id);
			}

			if ($debug) {
				$out->line('DEBUG: automation run complete!');
			}
		} elseif ($debug) {
			$out->line('DEBUG: No devices found for this automation pass.');
		}

		return 0;
	}

	private function bootCacti(string $root): void {
		CactiBootstrap::bootCli($root);

		ini_set('max_execution_time', '0');

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_automation.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/api_device.php';
		require_once CACTI_PATH_LIBRARY . '/api_tree.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/functions.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/reports.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';
	}
}
