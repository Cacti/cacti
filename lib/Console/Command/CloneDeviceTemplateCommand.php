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
 * Native replacement for cli/clone_device_template.php (device-template:clone).
 */
final class CloneDeviceTemplateCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Device Template Cloning Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'device-template:clone',
			Text::__('Clone a Cacti Device Template and its associated templates/queries.'),
			'clone_device_template',
			[
				new Setting('device-template', Text::__('Device Template ID to clone.'), 'ID', '0'),
				new Setting('device-template-name', Text::__('Device Template name for the clone.'), 'NAME', ''),
				new Setting('suffix', Text::__('Suffix appended to cloned object names.'), 'SUFFIX', ''),
				new Setting('list-template', Text::__('List a specific Device Template and its components.'), 'ID', '0'),
				new Setting('include-graph-templates', Text::__('Graph Templates to include (all or IDs).'), 'IDS', ''),
				new Setting('include-data-queries', Text::__('Data Queries to include (all or IDs).'), 'IDS', ''),
				new Setting('include-data-templates', Text::__('Data Templates to include (all or IDs).'), 'IDS', ''),
				new Setting('clone-graph-templates', Text::__('Graph Templates to clone (all or IDs).'), 'IDS', ''),
				new Setting('clone-data-queries', Text::__('Data Queries to clone (all or IDs).'), 'IDS', ''),
				new Setting('clone-data-templates', Text::__('Data Templates to clone (all or IDs).'), 'IDS', ''),
				new Flag('clone-xml', Text::__('Copy Data Query XML files when cloning Data Queries.')),
				new Flag('clone-scripts', Text::__('Copy Data Input scripts when cloning Data Templates.')),
				new Flag('list-all', Text::__('List all Device Templates.')),
				new Flag('quiet', Text::__('Do not prompt for confirmation.'), ['q']),
				new Flag('debug', Text::__('Enable verbose output.'), ['d']),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, Console $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_device.php';
		require_once CACTI_PATH_LIBRARY . '/api_graph.php';
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/data_query.php';

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		if ($in->flag('list-all')) {
			$this->listAllTemplates($out);

			return 0;
		}

		$listDevice = (int) $in->setting('list-template');

		if ($listDevice > 0) {
			return $this->listDeviceTemplate($listDevice, $out);
		}

		$templateId   = (int) $in->setting('device-template');
		$templateName = (string) $in->setting('device-template-name');
		$suffix       = (string) $in->setting('suffix');
		$cloneXml     = $in->flag('clone-xml');
		$cloneScript  = $in->flag('clone-scripts');
		$quiet        = $in->flag('quiet');

		$includeGt = (string) $in->setting('include-graph-templates');
		$cloneGt   = (string) $in->setting('clone-graph-templates');
		$includeDq = (string) $in->setting('include-data-queries');
		$cloneDq   = (string) $in->setting('clone-data-queries');
		$includeDt = (string) $in->setting('include-data-templates');
		$cloneDt   = (string) $in->setting('clone-data-templates');

		if ($cloneGt === '' && $includeGt === '') {
			$includeGt = 'all';
		}

		if ($cloneDq === '' && $includeDq === '') {
			$includeDq = 'all';
		}

		if ($cloneDt === '' && $includeDt === '') {
			$includeDt = 'all';
		}

		$out->line('---------------------------------------------------------------');
		$out->line('Performing pre-check for errors in arguments');
		$out->line('---------------------------------------------------------------');

		if ($templateId > 0) {
			$output = api_clone_device_template_check_for_errors(
				$templateId,
				$templateName,
				$includeGt,
				$cloneGt,
				$includeDq,
				$cloneDq,
				$includeDt,
				$cloneDt,
				$suffix,
				$cloneXml,
				$cloneScript
			);
		} else {
			$output = [
				'warnings' => [],
				'errors'   => ['FATAL: You must specify a Device Template ID to continue!'],
			];
		}

		if (cacti_sizeof($output['errors']) > 0 || cacti_sizeof($output['warnings']) > 0) {
			$out->warn('WARNING: Clone Device Template found issues.  You may correct these issues or continue.');

			if (cacti_sizeof($output['errors']) > 0) {
				foreach ($output['errors'] as $error) {
					$out->fail((string) $error);
				}

				return 1;
			}

			foreach ($output['warnings'] as $warning) {
				$out->warn((string) $warning);
			}
		} else {
			$out->line('NOTE: No Clone Device Template precheck errors Found!');
		}

		$out->line('------------------------------------------------------');

		if (!$quiet && !$out->confirm('Precheck completed with no Errors.  Do you want to continue?', false)) {
			$out->line('User does not wish to proceed.  Exiting!');

			return 1;
		}

		$out->line('Proceeding with Device Template Cloning');
		$out->line('------------------------------------------------------');

		$success = api_clone_device_template(
			$templateId,
			$templateName,
			$includeGt,
			$cloneGt,
			$includeDq,
			$cloneDq,
			$includeDt,
			$cloneDt,
			$suffix,
			$cloneXml,
			$cloneScript
		);

		return $success ? 0 : 1;
	}

	private function listAllTemplates(Console $out): void {
		global $device_classes;

		$deviceTemplates = db_fetch_assoc('SELECT * FROM host_template ORDER BY name');

		if (is_array($deviceTemplates) && cacti_sizeof($deviceTemplates) > 0) {
			$out->line('Device Templates');
			$out->line('-----------------------------------------------');
			$out->line(sprintf('%-8s %-40s %-25s', 'Id', 'Name', 'Class'));
			$out->line(sprintf('%-8s %-40s %-25s', str_repeat('-', 8), str_repeat('-', 40), str_repeat('-', 25)));

			foreach ($deviceTemplates as $dt) {
				$out->line(sprintf('%-8s %-40s %-25s', $dt['id'], $dt['name'], $device_classes[$dt['class']] ?? ''));
			}
		} else {
			$out->line('No Device Templates Found');
		}
	}

	private function listDeviceTemplate(int $templateId, Console $out): int {
		global $device_classes;

		$deviceTemplate = db_fetch_row_prepared('SELECT * FROM host_template WHERE id = ?', [$templateId]);

		if (!is_array($deviceTemplate) || !cacti_sizeof($deviceTemplate)) {
			$out->fail("FATAL: Device Template $templateId does not exist!");

			return 1;
		}

		$out->line('-----------------------------------------------');
		$out->line(sprintf('Id:    %s', $deviceTemplate['id']));
		$out->line(sprintf('Name:  %s', $deviceTemplate['name']));
		$out->line(sprintf('Class: %s', $device_classes[$deviceTemplate['class']] ?? ''));

		return 0;
	}
}
