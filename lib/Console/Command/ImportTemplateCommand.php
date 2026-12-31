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
 * Native replacement for cli/import_template.php (template:import).
 */
final class ImportTemplateCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Import Template Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'template:import',
			Text::__('Import a Cacti XML template from the command line.'),
			'import_template',
			[
				new Setting('filename', Text::__('The name of the XML file to import.'), 'FILE', ''),
				new Setting('profile-id', Text::__('Use a specific Data Source Profile ID when importing.'), 'ID', '0'),
				new Flag('preview', Text::__('Preview the Template Import without importing.')),
				new Flag('with-profile', Text::__('Use the default system Data Source Profile.')),
				new Flag('remove-orphans', Text::__('Remove orphaned elements not in the new template version.')),
				new Flag('replace-svalues', Text::__('Replace Data Query Suggested Value Patterns.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/CactiTemplate.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$filename       = trim((string) $in->setting('filename'));
		$profileId      = (int) $in->setting('profile-id');
		$withProfile    = $in->flag('with-profile');
		$removeOrphans  = $in->flag('remove-orphans');
		$replaceSvalues = $in->flag('replace-svalues');
		$preview        = $in->flag('preview');

		if ($profileId > 0) {
			if ($withProfile) {
				$out->warn("'--with-profile' and '--profile-id=N' are exclusive. Ignoring '--with-profile'");
			}

			$id = db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', [$profileId]);

			if (empty($id)) {
				$out->warn("Data Source Profile ID $profileId not found. Using System Default");
				$id = db_fetch_cell_prepared('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
			}
		} else {
			$id = db_fetch_cell_prepared('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
		}

		if (empty($id)) {
			$out->fail('FATAL: No valid Data Source Profiles found on the system.  Exiting!');

			return 1;
		}

		if ($filename === '') {
			$out->fail('no filename specified');

			return 1;
		}

		if (!file_exists($filename) || !is_readable($filename) || is_dir($filename)) {
			$out->fail("file $filename is not readable, or does not exist");

			return 1;
		}

		$xml = file_get_contents($filename);

		if ($xml === false) {
			$out->fail("Unable to read file $filename");

			return 1;
		}

		$out->line('Read ' . strlen($xml) . ' bytes of XML data');

		$result = $preview
			? \CactiTemplate::previewImport($xml, (int) $id, remove_orphans: $removeOrphans, replace_svalues: $replaceSvalues)
			: \CactiTemplate::import($xml, (int) $id, remove_orphans: $removeOrphans, replace_svalues: $replaceSvalues);

		if ($result->details !== []) {
			import_display_results($result->details, [], false, $preview);
		}

		if ($result->error !== null) {
			$out->fail('The Template import failed');

			foreach ($result->messages as $message) {
				$out->fail($message);
			}

			return 1;
		}

		return 0;
	}
}
