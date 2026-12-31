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
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/plugin_manage.php (plugin:manage).
 */
final class PluginManageCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Install Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'plugin:manage',
			Text::__('Install, enable, disable, or uninstall one or more Cacti plugins.'),
			'plugin_manage',
			[
				new RepeatableSetting('plugin', Text::__('Plugin directory name (repeatable).'), 'PLUGIN'),
				new Flag('upgrade', Text::__('Run a pending plugin upgrade.')),
				new Flag('install', Text::__('Install the plugin(s).')),
				new Flag('enable', Text::__('Enable the plugin(s).')),
				new Flag('disable', Text::__('Disable the plugin(s).')),
				new Flag('uninstall', Text::__('Uninstall the plugin(s).')),
				new Flag('allperms', Text::__('Grant all plugin realm permissions to admin accounts.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$upgrade   = $in->flag('upgrade');
		$install   = $in->flag('install');
		$enable    = $in->flag('enable');
		$disable   = $in->flag('disable');
		$uninstall = $in->flag('uninstall');
		$allperms  = $in->flag('allperms');
		$plugins   = $in->settings('plugin');

		if ($upgrade && ($install || $uninstall || $enable || $disable)) {
			$out->fail('FATAL: Option --upgrade can not be combined with --install, --uninstall, --enable or --disable');

			return 1;
		}

		if ($enable && $disable) {
			$out->fail('FATAL: Options --enable and --disable are mutually exclusive');

			return 1;
		}

		if ($install && $uninstall) {
			$out->fail('FATAL: Options --install and --uninstall are mutually exclusive');

			return 1;
		}

		if ($install && $disable) {
			$out->fail('FATAL: Options --install and --disable are mutually exclusive');

			return 1;
		}

		if ($uninstall && $enable) {
			$out->fail('FATAL: Options --uninstall and --enable are mutually exclusive');

			return 1;
		}

		CactiBootstrap::bootCli($root);

		$out->line('NOTE: ' . cacti_sizeof($plugins) . ' Plugins to be acted on.');
		$success = true;

		foreach ($plugins as $plugin) {
			$out->line("NOTE: Plugin '$plugin' processing started");

			if ($install) {
				$installed = false;

				if (is_dir(CACTI_PATH_PLUGINS . '/' . $plugin)) {
					$out->line("NOTE: Plugin directory for Plugin $plugin exists");

					if (!api_plugin_installed($plugin)) {
						$message = '';

						if (api_plugin_can_install($plugin, $message)) {
							$outcome = plugin_installer()->install($plugin);
							$result  = $outcome->ok;

							if (!$result) {
								$out->fail('ERROR: ' . $outcome->message);
							}

							$status = db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory = ?', [$plugin]);

							if ($result !== false && (int) $status === 4) {
								$out->line("NOTE: Plugin $plugin installed successfully.");
								$installed = true;

								if ($enable) {
									api_plugin_enable($plugin);

									if ((int) db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory = ?', [$plugin]) === 1) {
										$out->line("NOTE: Plugin $plugin enabled.");
									} else {
										$success   = false;
										$installed = false;
										$out->fail("ERROR: Plugin '$plugin' could not be enabled. Review the plugin settings and Cacti log.");
									}
								}
							} else {
								$success = false;

								if ($result !== false && (int) $status === 2) {
									$out->fail("ERROR: Plugin '$plugin' needs configuration. Review the plugin settings and Cacti log before enabling it.");
								} else {
									$out->fail("ERROR: Plugin '$plugin' installation failed. Review the plugin setup and Cacti log before enabling it.");
								}
							}
						} else {
							$success = false;
							$out->warn("WARNING: Plugin '$plugin' can not install.  Message is: $message");
						}
					} else {
						$status = db_fetch_cell_prepared('SELECT status FROM plugin_config WHERE directory = ?', [$plugin]);

						if ((int) $status === 2) {
							$success = false;
							$out->fail("ERROR: Plugin '$plugin' needs configuration. Review the plugin setup and Cacti log before enabling it.");
						} else {
							$installed = true;
							$out->warn("WARNING: Plugin '$plugin' already installed.");
						}
					}
				} else {
					$success = false;
					$out->warn("WARNING: Plugin '$plugin' missing plugin directory.  Plugin not installed");
				}

				if ($installed && $allperms && !$this->installAllRealms($plugin, $out)) {
					$success = false;
				}
			} elseif ($upgrade) {
				$outcome = plugin_installer()->upgrade($plugin);

				if ($outcome->ok) {
					$out->line('NOTE: ' . $outcome->message);
				} else {
					$success = false;
					$out->fail('ERROR: ' . $outcome->message);
				}
			} elseif ($uninstall || $disable || $enable) {
				if (($disable || $enable) && plugin_awaiting_upgrade($plugin)) {
					$success = false;
					$out->fail("ERROR: Plugin '$plugin' is Awaiting Upgrade. Run --upgrade before enabling or disabling it.");

					continue;
				}

				if ($disable) {
					$out->line("NOTE: Disabling Plugin $plugin.");

					if (!api_plugin_disable($plugin)) {
						$success = false;
						$out->fail("ERROR: Plugin '$plugin' could not be disabled. Review the Cacti log.");
					}
				}

				if ($uninstall) {
					$out->line("NOTE: Uninstalling Plugin $plugin.");
					$outcome = plugin_installer()->uninstall($plugin);

					if (!$outcome->ok) {
						$success = false;
						$out->fail('ERROR: ' . $outcome->message);
					}
				}

				if ($enable) {
					$out->line("NOTE: Enabling Plugin $plugin.");

					if (!api_plugin_enable($plugin)) {
						$success = false;
						$out->fail("ERROR: Plugin '$plugin' could not be enabled. Review the Cacti log.");
					}
				}
			}
		}

		return $success ? 0 : 1;
	}

	private function installAllRealms(string $plugin, CommandConsole $out): bool {
		$out->line("NOTE: Enabling Plugin '$plugin' permissions for administrative accounts");

		$realms = db_fetch_assoc_prepared('SELECT id FROM plugin_realms WHERE plugin = ?', [$plugin]);

		if (!cacti_sizeof($realms)) {
			return true;
		}

		$userIds = [(int) read_config_option('admin_user')];

		if (!empty($_SESSION['sess_user_id'])) {
			$userIds[] = (int) $_SESSION['sess_user_id'];
		}

		foreach (array_unique($userIds) as $userId) {
			if ($userId <= 0 || !db_fetch_cell_prepared('SELECT id FROM user_auth WHERE id = ?', [$userId])) {
				$out->fail("ERROR: Plugin '$plugin' permissions could not be granted: administrative account not found.");

				return false;
			}

			foreach ($realms as $realm) {
				if (!db_execute_prepared('REPLACE INTO user_auth_realm (user_id, realm_id) VALUES (?, ?)', [$userId, (int) $realm['id'] + 100])) {
					$out->fail("ERROR: Plugin '$plugin' permissions could not be granted. Review the Cacti log.");

					return false;
				}
			}
		}

		return true;
	}
}
