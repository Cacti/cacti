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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/add_datasource.php (data-source:add).
 */
final class AddDatasourceCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Add Data Source, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'data-source:add',
			Text::__('Add a Cacti data source for a host and data template.'),
			'add_datasource',
			[
				new Setting('host-id', Text::__('The numerical ID of the host.'), 'ID', ''),
				new Setting('data-template-id', Text::__('The numerical ID of the data template.'), 'ID', ''),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		require_once CACTI_PATH_LIBRARY . '/api_data_source.php';
		require_once CACTI_PATH_LIBRARY . '/poller.php';
		require_once CACTI_PATH_LIBRARY . '/utility.php';
		require_once CACTI_PATH_LIBRARY . '/template.php';

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$hostId         = filter_var($in->setting('host-id'), FILTER_VALIDATE_INT);
		$dataTemplateId = filter_var($in->setting('data-template-id'), FILTER_VALIDATE_INT);

		if ($hostId === false || $hostId < 0 || ($hostId > 0 && !db_fetch_cell_prepared('SELECT id FROM host WHERE id = ?', [$hostId]))) {
			$out->fail('You must supply a valid host-id!');

			return 1;
		}

		if ($dataTemplateId === false || $dataTemplateId <= 0 || !db_fetch_cell_prepared(
			'SELECT dt.id FROM data_template AS dt
			INNER JOIN data_template_data AS dtd ON dtd.data_template_id = dt.id
			WHERE dt.id = ? AND dtd.local_data_id = 0',
			[$dataTemplateId]
		)) {
			$out->fail('You must supply a valid data-template-id!');

			return 1;
		}

		$savedId = sql_save(
			[
				'id'               => '0',
				'data_template_id' => $dataTemplateId,
				'host_id'          => $hostId,
			],
			'data_local'
		);

		if ($savedId === false || (int) $savedId <= 0) {
			$out->fail('Failed to save data source.');

			return 1;
		}

		$localDataId = (int) $savedId;
		change_data_template($localDataId, $dataTemplateId);
		update_data_source_title_cache($localDataId);

		if ($hostId !== 0) {
			push_out_host($hostId, $localDataId);
		}

		$out->result("DS Added - DS[$localDataId]");

		return 0;
	}
}
