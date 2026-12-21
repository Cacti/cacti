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
 * Native replacement for cli/migrate_poller.php (poller:migrate).
 */
final class MigratePollerCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Permissions Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'poller:migrate',
			Text::__('Move Cacti devices from one data collector poller to another.'),
			'migrate_poller',
			[
				new Setting('source-poller', Text::__('Source Poller ID to move devices from.'), 'ID', '0'),
				new Setting('dest-poller', Text::__('Destination Poller ID to move devices to.'), 'ID', '0'),
				new Setting('host-ids', Text::__('Comma-separated host IDs to migrate.'), 'IDS', ''),
				new Flag('all', Text::__('Migrate all devices off the source poller.')),
				new Flag('quiet', Text::__('Suppress confirmation prompts and verbose output.'), ['q']),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
		require_once CACTI_PATH_LIBRARY . '/api_device.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/api_tree.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/snmp.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';

		$sourcePoller = (int) $in->setting('source-poller');
		$destPoller   = (int) $in->setting('dest-poller');
		$hostIdsRaw   = trim((string) $in->setting('host-ids'));
		$migrateAll   = $in->flag('all');
		$quietMode    = $in->flag('quiet');

		if ($sourcePoller <= 0 || $destPoller <= 0) {
			$out->fail('ERROR: Both --source-poller and --dest-poller are required and must be positive integers.');

			return 1;
		}

		if ($sourcePoller === $destPoller) {
			$out->fail('ERROR: Source and destination pollers cannot be the same');

			return 1;
		}

		if ($migrateAll && $hostIdsRaw !== '') {
			$out->fail('ERROR: Cannot specify both --all and --host-ids options');

			return 1;
		}

		if (!$migrateAll && $hostIdsRaw === '') {
			$out->fail('ERROR: Must specify exactly one migration option: --all or --host-ids');

			return 1;
		}

		if (!$quietMode) {
			$out->line('Validating pollers...');
		}

		if (!$this->pollerExists($sourcePoller, $out)) {
			$out->fail('ERROR: Source poller validation failed');

			return 1;
		}

		if (!$this->pollerExists($destPoller, $out)) {
			$out->fail('ERROR: Destination poller validation failed');

			return 1;
		}

		if (!$quietMode) {
			$out->line('All validations passed. Starting migration process...');
		}

		$migrationLogFile = CACTI_PATH_LOG . '/migration_log_' . date('Y-m-d_H-i-s') . '.txt';

		if ($migrateAll) {
			$devices = db_fetch_assoc_prepared('SELECT id, hostname, description, poller_id FROM host WHERE poller_id = ?', [$sourcePoller]);

			if (!is_array($devices) || $devices === []) {
				$out->warn("No devices found on poller $sourcePoller");

				return 0;
			}

			if (!$quietMode) {
				$out->line("Migration Mode: All devices from poller $sourcePoller");
				$out->line('Found ' . count($devices) . " device(s) on poller $sourcePoller");

				if (!$out->confirm("This will move ALL devices from Poller $sourcePoller to Poller $destPoller. Continue?", false)) {
					$out->line('Migration cancelled by user');

					return 0;
				}
			}

			$this->migrateDeviceRows(array_values($devices), $destPoller, $quietMode, $migrationLogFile, $out);
		} else {
			$hostIdArray = array_values(array_filter(
				array_map('trim', explode(',', $hostIdsRaw)),
				static fn (string $id): bool => is_numeric($id) && (int) $id > 0
			));

			if ($hostIdArray === []) {
				$out->fail('ERROR: No valid host IDs provided. Host IDs must be numeric and greater than 0.');

				return 1;
			}

			// migrateDeviceRows() reads each device itself and reports an id that names none
			$devices = array_map(static fn (string $id): array => ['id' => (int) $id], $hostIdArray);

			if (!$quietMode) {
				$out->line('Migration Mode: Specific host IDs');
				$out->line('Host IDs to migrate: ' . implode(', ', $hostIdArray));

				if (!$out->confirm('Move ' . count($hostIdArray) . " device(s) to Poller $destPoller?", false)) {
					$out->line('Migration cancelled by user');

					return 0;
				}
			}

			$this->migrateDeviceRows($devices, $destPoller, $quietMode, $migrationLogFile, $out);
		}

		if (!$quietMode) {
			$out->result('Script execution completed.');
		}

		return 0;
	}

	private function pollerExists(int $pollerId, CommandConsole $out): bool {
		$poller = db_fetch_row_prepared('SELECT id, name FROM poller WHERE id = ?', [$pollerId]);

		if (is_array($poller) && $poller !== []) {
			return true;
		}

		$out->fail("ERROR: Poller ID $pollerId does not exist");
		$out->line('Valid poller IDs are:');
		$pollers = db_fetch_assoc('SELECT id, name FROM poller ORDER BY id');

		if (is_array($pollers)) {
			foreach ($pollers as $p) {
				$out->line('  Poller ID: ' . $p['id'] . ' - Name: ' . $p['name']);
			}
		}

		return false;
	}

	/**
	 * @param list<array<string, mixed>> $devices
	 */
	private function migrateDeviceRows(array $devices, int $destPoller, bool $quietMode, string $migrationLogFile, CommandConsole $out): void {
		$successCount = 0;
		$errorCount   = 0;

		foreach ($devices as $device) {
			$full = db_fetch_row_prepared('SELECT * FROM host WHERE id = ?', [$device['id']]);

			if (!is_array($full) || $full === []) {
				$errorCount++;
				$out->fail('ERROR: Could not find device ' . $device['id']);

				continue;
			}

			$hostId = api_device_save(
				(int) $full['id'],
				(int) $full['host_template_id'],
				(string) $full['description'],
				(string) $full['hostname'],
				(string) $full['snmp_community'],
				(int) $full['snmp_version'],
				(string) $full['snmp_username'],
				(string) $full['snmp_password'],
				(int) $full['snmp_port'],
				(int) $full['snmp_timeout'],
				(string) $full['disabled'],
				(int) $full['availability_method'],
				(int) $full['ping_method'],
				(int) $full['ping_port'],
				(int) $full['ping_timeout'],
				(int) $full['ping_retries'],
				(string) $full['notes'],
				(string) $full['snmp_auth_protocol'],
				(string) $full['snmp_priv_passphrase'],
				(string) $full['snmp_priv_protocol'],
				(string) $full['snmp_context'],
				(string) $full['snmp_engine_id'],
				(int) $full['max_oids'],
				(int) $full['device_threads'],
				$destPoller,
				(int) $full['site_id'],
				(string) $full['external_id'],
				(string) $full['location'],
				(int) $full['bulk_walk_size'],
				(int) $full['snmp_options'],
				(int) $full['snmp_retries']
			);

			if (is_error_message() || (int) $hostId !== (int) $full['id']) {
				$errorCount++;
				$out->fail('ERROR: Failed to migrate device ' . $full['id'] . ' (' . $full['description'] . ')');

				continue;
			}

			$successCount++;
			cacti_log("Moving device {$full['description']} (ID: {$full['id']}) from Poller {$full['poller_id']} to Poller $destPoller", false, 'MIGRATE');
			file_put_contents($migrationLogFile, date('Y-m-d H:i:s') . " - Migrated device ID: {$full['id']}, Hostname: {$full['hostname']}, Description: {$full['description']}, From Poller: {$full['poller_id']} to Poller: $destPoller" . PHP_EOL, FILE_APPEND);

			if (!$quietMode) {
				$out->line("Moved device: {$full['description']} (ID: {$full['id']}) to Poller $destPoller");
			}
		}

		if (!$quietMode) {
			$out->line("Successfully migrated: $successCount device(s)");
			$out->line("Failed migrations: $errorCount device(s)");
		}
	}
}
