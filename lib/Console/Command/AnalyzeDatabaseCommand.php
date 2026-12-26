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
use Cacti\Console\Text;

/**
 * Native replacement for cli/analyze_database.php (database:analyze).
 */
final class AnalyzeDatabaseCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti Analyze Database Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'database:analyze',
			Text::__('Force an analyze of all Cacti database tables.'),
			'analyze_database',
			[
				CommandOptions::debug(),
				new Flag('local', Text::__('Perform the action on the local Data Collector only.')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);

		global $debug;

		$debug = $in->flag('debug');
		$local = $in->flag('local');
		$start = time();

		$out->line('NOTE: Analyzing All Cacti Database Tables');

		if (!$local && POLLER_ID > 1) {
			db_switch_remote_to_main();
			$out->line('NOTE: Repairing Tables for Main Database');
		} else {
			$out->line('NOTE: Repairing Tables for Local Database');
		}

		$tables = db_fetch_assoc('SHOW TABLES');

		if (is_array($tables) && cacti_sizeof($tables)) {
			$binlog = db_binlog_enabled();

			foreach ($tables as $table) {
				$tableName = (string) reset($table);

				// a table name cannot be bound, so only plain names are analyzed
				$identifier = db_is_safe_identifier($tableName) ? db_format_qualified_identifier($tableName) : false;

				if ($identifier === false) {
					$out->line('WARNING: Skipping a table whose name is not a plain identifier');

					continue;
				}

				$statement = $binlog ? 'ANALYZE NO_WRITE_TO_BINLOG TABLE ' : 'ANALYZE TABLE ';
				$status    = db_execute($statement . $identifier);
				$out->line("NOTE: Analyzing Table -> '$tableName'" . ($binlog ? ' without writing to the binlog' : '') . ($status == 0 ? ' Failed' : ' Successful'));
			}

			cacti_log('ANALYSIS STATS: Analyzing Cacti Tables Complete.  Total time ' . (time() - $start) . ' seconds.', false, 'SYSTEM');
		}

		return 0;
	}
}
