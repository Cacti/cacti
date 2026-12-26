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
use Cacti\Installer\CompletionWarnings;
use Cacti\Installer\RunReport;
use Cacti\Installer\UpgradePlan;

/**
 * Native replacement for cli/upgrade_database.php (database:upgrade).
 */
final class UpgradeDatabaseCommand implements Command {
	public function __construct(private readonly string $root = '') {
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'database:upgrade',
			Text::__('Upgrade the Cacti database schema to the current version.'),
			aliases: ['upgrade_database'],
			parameters: [
				new Setting('forcever', Text::__('Force the starting Cacti version.'), 'VERSION', ''),
				new Flag('local', Text::__('Perform action on the local remote collector database.')),
				new Flag('debug', Text::__('Display verbose output during execution.'), ['d']),
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, CommandConsole $out): int {
		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if ($in->flag('version')) {
			$out->result(sprintf('Cacti Database Upgrade Utility, Version %s, %s', $this->readVersion($root), $this->readCopyright()));

			return 0;
		}

		require_once $root . '/install/preflight.php';
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/data_query.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';
		require_once CACTI_PATH_INSTALL . '/functions.php';

		ini_set('max_execution_time', '0');

		if (!defined('IN_CACTI_INSTALL')) {
			define('IN_CACTI_INSTALL', 1);
		}

		global $debug, $cli_upgrade, $database_upgrade_status, $cacti_upgrade_version, $cacti_version_codes;

		$debug       = $in->flag('debug');
		$cli_upgrade = true;
		$local       = $in->flag('local');
		$forcever    = trim((string) $in->setting('forcever'));

		if (!$local && POLLER_ID > 1) {
			db_switch_remote_to_main();
			$out->line('NOTE: Repairing Tables for Main Database');
		} else {
			$out->line('NOTE: Repairing Tables for Local Database');
		}

		$oldCactiVersion = $forcever === ''
			? format_cacti_version(get_cacti_db_version(), 3)
			: format_cacti_version($forcever, 3);

		$oldVersionIndex = array_key_exists($oldCactiVersion, $cacti_version_codes) ? $oldCactiVersion : '';

		if (cacti_version_compare($oldCactiVersion, CACTI_VERSION, '=')) {
			$out->fail('ERROR: Your Cacti is already up to date' . PHP_EOL . '  - from: v' . get_cacti_version_text(false, $oldCactiVersion) . PHP_EOL . '      to: v' . CACTI_VERSION_BRIEF_FULL);

			return 1;
		}

		if ($oldCactiVersion === '') {
			$out->fail("You have created a new database, but have not yet imported the 'cacti.sql' file.");

			return 1;
		}

		if (cacti_version_compare($oldCactiVersion, '0.7', '<')) {
			$out->fail('ERROR: You are attempting to install cacti ' . CACTI_VERSION . " onto a 0.6.x database.\nTo continue, you must create a new database, import 'cacti.sql' into it,\nand\tupdate 'include/config.php' to point to the new database.");

			return 1;
		}

		if ($oldVersionIndex === '') {
			$out->fail('ERROR: Unable to identify version, cannot upgrade.' . PHP_EOL . '  - from: v' . get_cacti_version_text(false, $oldCactiVersion) . PHP_EOL . '      to: v' . CACTI_VERSION_BRIEF_FULL);

			return 1;
		}

		if (!register_process_start('install', 'master', 0, 86400)) {
			$out->fail('ERROR: An installation or upgrade is already in progress.');

			return 1;
		}

		$upgradeFailed = false;
		require_once CACTI_PATH_LIBRARY . '/Installer/RunReport.php';
		require_once CACTI_PATH_LIBRARY . '/Installer/CompletionWarnings.php';
		require_once CACTI_PATH_LIBRARY . '/Installer/UpgradePlan.php';
		$report   = new RunReport();
		$warnings = new CompletionWarnings();
		set_config_option('maintenance_lastrun_installer_report', $report->encode());

		try {
			$planVersions = array_values(array_filter(
				array_map('strval', array_keys($cacti_version_codes)),
				static fn (string $version): bool => is_file(CACTI_PATH_INSTALL . '/upgrades/' . str_replace('.', '_', $version) . '.php')
			));
			$out->line((new UpgradePlan($oldCactiVersion, CACTI_VERSION, $planVersions))->encode());
			$out->line(__('Before upgrading, stop polling and other writes, and back up the database, configuration, plugins and RRD files. Verify that the backup can be restored. Schema changes cannot generally be rolled back as one transaction. Restore the matching database and files together if recovery is required. See docs/INSTALLER_RECOVERY.md.'));
			$out->line('Upgrading from v' . get_cacti_version_text(false, $oldCactiVersion));

			$prevVersion = $oldCactiVersion;
			$origVersion = get_cacti_db_version();

			foreach ($cacti_version_codes as $cacti_upgrade_version => $hashCode) {
				if (cacti_version_compare($oldCactiVersion, (string) $cacti_upgrade_version, '>=')) {
					continue;
				}

				$upgradeFile     = CACTI_PATH_INSTALL . '/upgrades/' . str_replace('.', '_', (string) $cacti_upgrade_version) . '.php';
				$upgradeFunction = 'upgrade_to_' . str_replace('.', '_', (string) $cacti_upgrade_version);

				if (file_exists($upgradeFile)) {
					$started = hrtime(true);
					$out->line('Performing Database Upgrade');
					$out->line('  - from v' . $prevVersion . ' (DB ' . $origVersion . ')');
					$out->line('      to v' . $cacti_upgrade_version);

					try {
						include $upgradeFile;

						if (function_exists($upgradeFunction)) {
							call_user_func($upgradeFunction);
							$status = $this->dbInstallErrors((string) $cacti_upgrade_version, $debug, $out);
						} else {
							$status = DB_STATUS_ERROR;
							$out->fail('Error: upgrade function (' . $upgradeFunction . ') not found');
						}
					} catch (\Throwable $exception) {
						$report->record('migration', (hrtime(true) - $started) / 1e9, false, (string) $cacti_upgrade_version);

						throw $exception;
					}

					$report->record('migration', (hrtime(true) - $started) / 1e9, $status > DB_STATUS_WARNING, (string) $cacti_upgrade_version);
					set_config_option('maintenance_lastrun_installer_report', $report->encode());

					if ($status <= DB_STATUS_WARNING) {
						$upgradeFailed = true;

						break;
					}
				}

				$target = cacti_version_compare(CACTI_VERSION, (string) $cacti_upgrade_version, '=');

				if ($target) {
					/** @var array<string, mixed> $authentication */
					$authentication = [];
					/** @var list<string> $drift */
					$drift          = [];

					foreach ([
						'schema' => static function () use (&$drift): string {
							return install_verify_schema_columns(true, $drift);
						},
						'authentication' => static function () use (&$authentication): string {
							return install_verify_authentication($authentication);
						},
					] as $operation => $verify) {
						$started = hrtime(true);
						$error   = $verify();
						$report->record($operation, (hrtime(true) - $started) / 1e9, $error === '');

						if ($error !== '') {
							$out->fail($error);
							$upgradeFailed = true;

							break;
						}
					}

					if ($upgradeFailed) {
						break;
					}

					$warnings = $warnings->withAuthentication($authentication);

					if ($drift !== []) {
						$out->warn('WARNING: ' . __('Columns missing since before this upgrade, which no migration adds: %s', implode(', ', $drift)));
					}
				}

				if ($target || cacti_version_compare($origVersion, (string) $cacti_upgrade_version, '<')) {
					$started = hrtime(true);
					$written = (bool) db_execute_prepared('UPDATE version SET cacti = ?', [$target ? CACTI_VERSION_FULL : $cacti_upgrade_version]);

					if ($written && $target) {
						$version = db_fetch_row('SELECT COUNT(*) AS row_count, MAX(cacti) AS cacti FROM version');
						$written = is_array($version) && (int) $version['row_count'] === 1 && $version['cacti'] === CACTI_VERSION_FULL;
					}

					$report->record('version', (hrtime(true) - $started) / 1e9, $written, (string) $cacti_upgrade_version);
					set_config_option('maintenance_lastrun_installer_report', $report->encode());

					if (!$written) {
						$upgradeFailed = true;

						break;
					}

					$origVersion = $target ? CACTI_VERSION_FULL : (string) $cacti_upgrade_version;
				}

				$prevVersion = (string) $cacti_upgrade_version;

				if ($target) {
					break;
				}
			}
		} catch (\Throwable $exception) {
			$upgradeFailed = true;
			$out->fail($exception->getMessage());
			cacti_log('ERROR: Unexpected upgrade failure: ' . $exception->getMessage(), false, 'INSTALL');
			$out->fail(__('Unexpected upgrade failure. Preserve the installer report and follow docs/INSTALLER_RECOVERY.md before retrying.'));
		} finally {
			$report->finish(!$upgradeFailed, $warnings);
			set_config_option('maintenance_lastrun_installer_report', $report->encode());
			unregister_process('install', 'master', 0);
		}

		foreach (install_completion_messages($warnings) as $message) {
			$out->warn('WARNING: ' . $message);
		}

		return $upgradeFailed ? 1 : 0;
	}

	private function dbInstallErrors(string $cactiVersion, bool $debug, CommandConsole $out): int {
		global $database_upgrade_status, $database_statuses;

		$errorStatus = DB_STATUS_SKIPPED;

		if (!isset($database_upgrade_status) || !isset($database_upgrade_status[$cactiVersion])) {
			return $errorStatus;
		}

		foreach ($database_upgrade_status[$cactiVersion] as $cacheItem) {
			$status = (int) $cacheItem['status'];
			$error  = empty($cacheItem['error']) ? '<no error>' : (string) $cacheItem['error'];
			$sql    = (string) $cacheItem['sql'];

			if ($errorStatus > $status) {
				$errorStatus = $status;
			}

			if ($debug || $status < DB_STATUS_SUCCESS) {
				$dbStatus = $database_statuses[$status] ?? '[Unknown]';
				$out->line(sprintf("\n################################\n%-10s   -   %s\n+------------------------------+\n%s\n################################", $dbStatus, $error, clean_up_lines($sql)));
			}
		}

		return $errorStatus;
	}

	private function readVersion(string $root): string {
		if (function_exists('get_cacti_cli_version')) {
			return (string) get_cacti_cli_version();
		}

		$versionFile = $root . '/include/cacti_version';

		return is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '1.3.0';
	}

	private function readCopyright(): string {
		return defined('COPYRIGHT_YEARS') ? COPYRIGHT_YEARS : 'Copyright (C) 2004-2026 The Cacti Group';
	}
}
