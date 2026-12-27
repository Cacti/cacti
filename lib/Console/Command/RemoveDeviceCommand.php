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
 * Native replacement for cli/remove_device.php (device:remove).
 */
final class RemoveDeviceCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Remove Device Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'device:remove',
			Text::__('Remove Cacti devices matching IDs, hostnames, or descriptions.'),
			'remove_device',
			[
				new Setting('description', Text::__('Host description or regex/substring to match.'), 'DESC', ''),
				new Setting('ip', Text::__('Hostname/IP or regex/substring to match.'), 'HOST', ''),
				new Setting('id', Text::__('Comma-separated list of positive device IDs.'), 'IDS', ''),
				new Flag('confirm', Text::__('Actually remove matched devices instead of dry-run listing.')),
				new Flag('quiet', Text::__('Suppress table output.'), ['q']),
				new Flag('debug', Text::__('Enable debug logging.'), ['d']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		// remove_device.php printed its help when it was given nothing
		if (InvocationArgv::toArgv($in) === []) {
			$out->result(implode("\n", Help::command('cacti', $this->spec())));

			return 0;
		}

		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_device.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/snmp.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$description = trim((string) $in->setting('description'));
		$ip          = trim((string) $in->setting('ip'));
		$idRaw       = trim((string) $in->setting('id'));
		$quietMode   = $in->flag('quiet');
		$confirm     = $in->flag('confirm');
		$debug       = $in->flag('debug');

		$idsId = [];

		if ($idRaw !== '') {
			if (!preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D', $idRaw)) {
				$out->fail('ERROR: Supply a comma-separated list of positive device IDs.');

				return 1;
			}

			$idsId = explode(',', $idRaw);
		}

		$idsHost = [];
		$idsIp   = [];

		if ($description !== '') {
			if ($debug) {
				cacti_log('REMOTE DEBUG: Searching hosts by description...', false, 'WEBSVCS');
			}

			$idsHost = array_rekey(
				db_fetch_assoc_prepared(
					'SELECT id FROM host WHERE description RLIKE ? OR description LIKE ?',
					[$description, '%' . $description . '%']
				),
				'id',
				'id'
			);

			if (cacti_sizeof($idsHost) === 0) {
				$out->fail("ERROR: Unable to find host in the database matching description ($description)");

				return 1;
			}
		}

		if ($ip !== '') {
			if ($debug) {
				cacti_log('REMOTE DEBUG: Searching hosts by IP...', false, 'WEBSVCS');
			}

			$idsIp = array_rekey(
				db_fetch_assoc_prepared(
					'SELECT id FROM host WHERE hostname RLIKE ? OR hostname LIKE ?',
					[$ip, '%' . $ip . '%']
				),
				'id',
				'id'
			);

			if (cacti_sizeof($idsIp) === 0) {
				$out->fail("ERROR: Unable to find host in the database matching IP ($ip)");

				return 1;
			}
		}

		$ids = array_merge($idsHost, $idsIp, $idsId);

		if ($ids === []) {
			$out->fail('ERROR: Supply an IP, description or device ID.');

			return 1;
		}

		$placeholders = implode(', ', array_fill(0, count($ids), '?'));
		$hosts        = db_fetch_assoc_prepared(
			'SELECT id, hostname, description FROM host WHERE id IN (' . $placeholders . ')',
			$ids
		);
		$idsFound = array_column($hosts, 'id');

		if (!$quietMode && cacti_sizeof($hosts) > 0) {
			$out->line(sprintf('%8s | %30s | %30s', 'id', 'host', 'description'));

			foreach ($hosts as $host) {
				$out->line(sprintf('%8d | %30s | %30s', (int) $host['id'], (string) $host['hostname'], (string) $host['description']));
			}

			$out->line('');
		}

		if ($confirm) {
			if (cacti_sizeof($idsFound) > 0) {
				$idsConfirm = implode(', ', $idsFound);

				if (!$quietMode) {
					$out->line("Removing devices with ids: $idsConfirm");
				}

				api_device_remove_multi($idsFound);

				if (is_error_message()) {
					$out->fail('ERROR: Failed to remove devices');

					return 1;
				}

				$out->result("Success - removed device-ids: $idsConfirm");

				foreach ($hosts as $host) {
					cacti_log(
						'Device Removed via remove_device.php - Device ID: ' .
						$host['id'] .
						', Hostname: ' .
						$host['hostname'] .
						', Description: ' .
						$host['description'],
						false,
						'CLI'
					);
				}
			} else {
				$out->notice('No devices found that match your search criteria.');
			}
		} else {
			$out->hint('Please use --confirm to remove these devices');
		}

		return 0;
	}
}
