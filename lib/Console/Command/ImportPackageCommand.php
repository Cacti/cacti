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
 * Native replacement for cli/import_package.php (package:import).
 */
final class ImportPackageCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Import Template Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'package:import',
			Text::__('Import a signed Cacti Package (.xml.gz) from the command line.'),
			'import_package',
			[
				new Setting('filename', Text::__('The name of the gzipped package file to import.'), 'FILE', ''),
				new Setting('profile-id', Text::__('Use a specific Data Source Profile ID when importing.'), 'ID', ''),
				new Flag('info', Text::__('Output the info section of the package without importing.')),
				new Flag('preview', Text::__('Preview the package import without making changes.')),
				new Flag('with-profile', Text::__('Use the default system Data Source Profile.')),
				new Flag('use-profile', Text::__('Use the package Data Source Profile.')),
				new Flag('remove-orphans', Text::__('Remove orphaned elements not in the new template version.')),
				new Flag('replace-svalues', Text::__('Replace Data Query Suggested Value Patterns.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/import.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';
		require_once CACTI_PATH_LIBRARY . '/xml.php';

		ini_set('zlib.output_compression', '0');

		if (POLLER_ID > 1) {
			$out->fail('FATAL: This utility is designed for the main Data Collector only');

			return 1;
		}

		global $preview_only;

		$filename       = trim((string) $in->setting('filename'));
		$profileIdRaw   = trim((string) $in->setting('profile-id'));
		$withProfile    = $in->flag('with-profile');
		$removeOrphans  = $in->flag('remove-orphans');
		$replaceSvalues = $in->flag('replace-svalues');
		$preview_only   = $in->flag('preview');
		$infoOnly       = $in->flag('info');

		if ($withProfile && $profileIdRaw !== '') {
			$out->fail('The argument --with-profile can not be used in conjunction with --profile-id.');

			return 1;
		}

		if ($infoOnly) {
			if ($filename === '' || !is_readable($filename) || !file_exists($filename) || is_dir($filename)) {
				$out->fail("ERROR: file $filename is not readable, is a directory or does not exist");

				return 1;
			}

			$result = import_package($filename, preview: $preview_only, info_only: true);

			if ($result !== false && cacti_sizeof($result)) {
				$out->line((string) json_encode($result));

				return 0;
			}

			$out->fail('FATAL: Error processing package file.  Info not returned');

			return 1;
		}

		if ($profileIdRaw !== '') {
			$exists = db_fetch_cell_prepared('SELECT id FROM data_source_profiles WHERE id = ?', [$profileIdRaw]);

			if (empty($exists)) {
				$out->fail('FATAL: Data Source Profile ID ' . $profileIdRaw . ' does not exist!');

				return 1;
			}

			$profileId = (int) $profileIdRaw;
		} else {
			$profileId = (int) db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1');
		}

		if ($filename === '') {
			$out->fail('ERROR: no filename specified');

			return 1;
		}

		if (!file_exists($filename) || !is_readable($filename) || is_dir($filename)) {
			$out->fail("ERROR: file $filename is not readable, is a directory or does not exist");

			return 1;
		}

		$size = filesize($filename);
		$fp   = fopen($filename, 'r');
		$data = ($fp !== false && $size !== false && $size > 0) ? fread($fp, $size) : '';

		if (is_resource($fp)) {
			fclose($fp);
		}

		$out->line('Read ' . strlen((string) $data) . ' bytes of Package data');

		$result = import_package($filename, $profileId, $removeOrphans, $replaceSvalues, $preview_only);

		if ($result === false) {
			$out->fail("ERROR: file $filename import process failed due to errors with the XML file");

			return 1;
		}

		import_display_results($result[0], $result[1], false, $preview_only);

		return 0;
	}
}
