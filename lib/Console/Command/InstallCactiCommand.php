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
use Cacti\Console\Exception\UsageError;
use Cacti\Console\Input\Invocation;
use Cacti\Console\Output\CommandConsole;
use Cacti\Console\Spec\CommandSpec;
use Cacti\Console\Spec\Flag;
use Cacti\Console\Spec\RepeatableSetting;
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/install_cacti.php (system:install).
 */
final class InstallCactiCommand implements Command {
	public function __construct(private readonly string $root = '') {
	}

	#[\Override]
	public function spec(): CommandSpec {
		return new CommandSpec(
			'system:install',
			Text::__('Run the Cacti CLI installer or upgrader.'),
			aliases: ['install_cacti'],
			parameters: [
				new Setting('ini', Text::__('Load install options from an INI file.'), 'FILE', '', ['i']),
				new Setting('json', Text::__('Load install options from a JSON file.'), 'FILE', '', ['j']),
				new Setting('lang', Text::__('Default installer language.'), 'LANG', ''),
				new Setting('language', Text::__('Default installer language.'), 'LANG', '', ['l']),
				new Setting('mode', Text::__('Install mode.'), 'MODE', '', ['m']),
				new Setting('profile', Text::__('Collection profile ID.'), 'ID', '', ['p']),
				new Setting('rrdtool', Text::__('RRDtool version.'), 'VER', '', ['r']),
				new Setting('theme', Text::__('Default UI theme.'), 'THEME', '', ['t']),
				new Setting('cron', Text::__('Cron interval.'), 'SEC', '', ['c']),
				new Setting('automationmode', Text::__('Automation enabled setting.'), 'VAL', ''),
				new Setting('automationrange', Text::__('Automation IP range.'), 'RANGE', ''),
				new Setting('notifyadmin', Text::__('Notify admin (true/false).'), 'BOOL', '', ['n']),
				new Setting('adminemailaddress', Text::__('Admin email address.'), 'EMAIL', '', ['e']),
				new RepeatableSetting('path', Text::__('Path option (key:value).'), 'OPT'),
				new RepeatableSetting('snmp', Text::__('SNMP option (key:value).'), 'OPT'),
				new RepeatableSetting('table', Text::__('Table check option.'), 'OPT'),
				new RepeatableSetting('template', Text::__('Template option.'), 'OPT'),
				new Flag('accept-eula', Text::__('Accept the End User License Agreement.')),
				new Flag('install', Text::__('Execute the installation or upgrade.')),
				new Flag('force', Text::__('Force installation even if checks warn.'), ['f']),
				new Flag('debug', Text::__('Enable installer debug logging.'), ['d']),
				new RepeatableSetting('debug-level', Text::__('Enable installer debug logging.'), 'CATEGORY:LEVEL'),
				new Flag('version', Text::__('Show the command version.'), ['V', 'v']),
			]
		);
	}

	#[\Override]
	public function handle(Invocation $in, CommandConsole $out): int {
		$root = $this->root !== '' ? $this->root : dirname(__DIR__, 3);

		if ($in->flag('version')) {
			$out->result(sprintf('Cacti Install Utility, Version %s, %s', $this->readVersion($root), $this->readCopyright()));

			return 0;
		}

		require_once $root . '/install/preflight.php';
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_INSTALL . '/functions.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';

		if (!defined('log_install_echo')) {
			define('log_install_echo', 'on');
		}

		$options       = [];
		$shouldInstall = $in->flag('install');
		$forceInstall  = $in->flag('force');

		$iniFile  = trim((string) $in->setting('ini'));
		$jsonFile = trim((string) $in->setting('json'));

		if ($iniFile !== '') {
			$loaded = $this->loadOptionsFile($iniFile, false, $out);

			if ($loaded === null) {
				return 1;
			}

			$options = $loaded;
		}

		if ($jsonFile !== '') {
			$loaded = $this->loadOptionsFile($jsonFile, true, $out);

			if ($loaded === null) {
				return 1;
			}

			$options = $loaded;
		}

		$options['Runtime'] = 'Cli';

		if ($in->flag('accept-eula')) {
			$options['Eula'] = 'Accepted';
		}

		$scalarMap = [
			'automationmode'  => 'AutomationMode',
			'automationrange' => 'AutomationRange',
			'cron'            => 'CronInterval',
			'lang'            => 'Language',
			'language'        => 'Language',
			'mode'            => 'Mode',
			'profile'         => 'Profile',
			'rrdtool'         => 'RRDVersion',
			'theme'           => 'Theme',
		];

		foreach ($scalarMap as $opt => $key) {
			$val = trim((string) $in->setting($opt));

			if ($val !== '') {
				$options[$key] = $val;
			}
		}

		$notifyAdmin = trim((string) $in->setting('notifyadmin'));

		if ($notifyAdmin !== '') {
			$options['notify_admin'] = cacti_strtolower($notifyAdmin) === 'true' ? 'on' : '';
		}

		$email = trim((string) $in->setting('adminemailaddress'));

		if ($email !== '') {
			if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
				$out->fail('ERROR: Invalid email address');

				return 1;
			}

			$options['AdminEmailAddress'] = $email;
		}

		$options   = $this->mergeSettings($in, $options);
		$logLevels = $this->debugLevels($in);

		if (!register_process_start('install', 'master', 0, 86400)) {
			$out->fail('An Installation was already in progress');

			return 1;
		}

		try {
			db_execute("DELETE FROM settings WHERE name like 'log_install%' or name = 'install_eula'");

			foreach ($logLevels as $name => $level) {
				set_config_option($name, $level);
			}

			include_once CACTI_PATH_LIBRARY . '/api_automation.php';
			include_once CACTI_PATH_LIBRARY . '/api_automation_tools.php';
			include_once CACTI_PATH_LIBRARY . '/api_data_source.php';
			include_once CACTI_PATH_LIBRARY . '/api_device.php';
			include_once CACTI_PATH_LIBRARY . '/data_query.php';
			include_once CACTI_PATH_LIBRARY . '/import.php';
			include_once CACTI_PATH_LIBRARY . '/installer.php';
			include_once CACTI_PATH_LIBRARY . '/utility.php';

			$options['Step'] = \Installer::STEP_INSTALL_CONFIRM;
			$installer       = new \Installer($options);

			if ($this->reportErrors($installer->getErrors(), $out)) {
				return 1;
			}

			log_install_always('cli', 'Installer prepared for ' . match ($installer->getMode()) {
				\Installer::MODE_INSTALL   => 'INSTALL CORE',
				\Installer::MODE_POLLER    => 'INSTALL POLLER',
				\Installer::MODE_UPGRADE   => 'UPGRADE',
				\Installer::MODE_DOWNGRADE => 'DOWNGRADE',
				default                    => 'no',
			} . ' action');

			if ($installer->getStep() === \Installer::STEP_INSTALL_CONFIRM && $shouldInstall) {
				$time = $forceInstall ? '-b' : '';

				if ($installer->getMode() === \Installer::MODE_UPGRADE) {
					$out->line($installer->getUpgradePlan()->encode());
					log_install_always('cli', __('Before upgrading, stop polling and other writes, and back up the database, configuration, plugins and RRD files. Verify that the backup can be restored. Schema changes cannot generally be rolled back as one transaction. Restore the matching database and files together if recovery is required. See docs/INSTALLER_RECOVERY.md.'));
				}
				log_install_always('cli', 'Starting installation...');

				if (!\Installer::beginInstall($time, $installer)) {
					$out->fail('Installation failed. Check the installer log.');
					$this->reportErrors($installer->getErrors(), $out);

					return 1;
				}
			}

			$step = $installer->getStep();

			if ($step === \Installer::STEP_COMPLETE) {
				foreach (\Installer::getCompletionWarnings() as $warning) {
					$out->warn($warning);
				}
				log_install_always('cli', 'Installation has now completed, you may launch the web console');

				return 0;
			}

			if (!$shouldInstall && $step === \Installer::STEP_INSTALL_CONFIRM) {
				log_install_always('cli', 'No errors were detected.  Install not performed as --install not specified');

				return 0;
			}

			$out->fail(sprintf('Installation stopped at step %d.', $step));
			$this->reportErrors($installer->getErrors(), $out);

			return 1;
		} finally {
			unregister_process('install', 'master', 0);
		}
	}

	/**
	 * Print the errors the installer recorded and return whether there were any.
	 *
	 * @param array<string, array<int|string, bool|float|int|string|null>> $sections
	 */
	private function reportErrors(array $sections, CommandConsole $out): bool {
		$sections = array_filter($sections);
		$count    = 0;

		foreach ($sections as $section => $errors) {
			foreach ($errors as $key => $message) {
				// some errors are recorded without a section, and some as a plain list
				$label = is_int($key) ? $section : $section . ' ' . $key;
				$out->fail($section === '' ? (string) $message : $label . ': ' . $message);
				$count++;
			}
		}

		if ($count > 0) {
			$out->fail(sprintf(
				'Unable to continue as %d issue%s in %d section%s were found.',
				$count,
				$count === 1 ? '' : 's',
				count($sections),
				count($sections) === 1 ? '' : 's'
			));
		}

		return $count > 0;
	}

	/**
	 * @return array<string, int>
	 */
	private function debugLevels(Invocation $in): array {
		$levels = $in->flag('debug') ? ['log_install' => POLLER_VERBOSITY_DEBUG] : [];

		foreach ($in->settings('debug-level') as $value) {
			if (!preg_match('/^([a-zA-Z0-9_-]*)(?::([0-9]+))?$/D', $value, $parts)) {
				throw new UsageError('Expected --debug-level=category:level', $in->spec);
			}

			$name          = $parts[1] === '' ? 'log_install' : 'log_install_' . $parts[1];
			$level         = isset($parts[2]) ? (int) $parts[2] : ($levels[$name] ?? log_install_level($name, POLLER_VERBOSITY_DEBUG)) + 1;
			$levels[$name] = max(POLLER_VERBOSITY_NONE, min(POLLER_VERBOSITY_DEBUG, $level));
		}

		return $levels;
	}

	/**
	 * @param  array<mixed, mixed> $options
	 * @return array<mixed, mixed>
	 */
	private function mergeSettings(Invocation $in, array $options): array {
		$groups = [
			'path'     => ['Paths', 'path_'],
			'snmp'     => ['SnmpOptions', 'Snmp'],
			'table'    => ['Tables', 'chk_table_'],
			'template' => ['Templates', 'chk_template_'],
		];

		foreach ($groups as $option => [$group, $prefix]) {
			foreach ($in->settings($option) as $pair) {
				// A path or other value can contain additional colons.
				$parts = explode(':', $pair, 2);
				$name  = trim($parts[0]);

				if ($name === '' || $name === $prefix || !isset($parts[1])) {
					throw new UsageError("Expected --$option=key:value", $in->spec);
				}

				if (isset($options[$group]) && !is_array($options[$group])) {
					throw new UsageError("Invalid installer option group $group", $in->spec);
				}

				if ($option === 'template') {
					$name = str_replace('.', '_', $name);
				}

				$key                   = str_starts_with($name, $prefix) ? $name : $prefix . $name;
				$options[$group][$key] = trim($parts[1]);
			}
		}

		return $options;
	}

	/**
	 * @return array<mixed, mixed>|null
	 */
	private function loadOptionsFile(string $file, bool $json, CommandConsole $out): ?array {
		if (!file_exists($file) || !is_readable($file)) {
			$out->fail("ERROR: File $file does not exist or is not readable");

			return null;
		}

		if ($json) {
			$contents = file_get_contents($file);

			if (!is_string($contents) || $contents === '') {
				$out->fail("ERROR: Unable to import options from file '$file'");

				return null;
			}

			$decoded = json_decode($contents, true);

			if (!is_array($decoded) || $decoded === []) {
				$out->fail("ERROR: Failed to decode options in file '$file'");

				return null;
			}

			return $decoded;
		}

		$parsed = parse_ini_file($file);

		if (!is_array($parsed) || $parsed === []) {
			$out->fail("ERROR: Unable to import options from file '$file'");

			return null;
		}

		return $parsed;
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
