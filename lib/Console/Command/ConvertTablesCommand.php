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
 * Native replacement for cli/convert_tables.php (database:convert-tables).
 */
final class ConvertTablesCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Database Conversion Utility, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'database:convert-tables',
			Text::__('Convert Cacti database tables to InnoDB, UTF8, or Dynamic row format.'),
			'convert_tables',
			[
				new Setting('table', Text::__('The name of a single table to change.'), 'TABLE', '', ['t']),
				new Setting('skip-innodb', Text::__('Space-separated tables to skip converting to InnoDB.'), 'TABLES', '', ['n']),
				new Setting('size', Text::__('Maximum table row count to convert.'), 'ROWS', '1000000', ['s']),
				new Flag('innodb', Text::__('Convert MyISAM/Aria tables to InnoDB.'), ['i']),
				new Flag('utf8', Text::__('Convert non-UTF8 tables to utf8mb4_unicode_ci.'), ['u']),
				new Flag('latin1', Text::__('Convert non-latin1 tables to latin1.'), ['l']),
				new Flag('rebuild', Text::__('Compress/optimize existing InnoDB tables.'), ['r']),
				new Flag('dynamic', Text::__('Convert tables to Dynamic row format.')),
				new Flag('local', Text::__('Perform action on local remote collector database.')),
				new Flag('force', Text::__('Proceed regardless of table size.'), ['f']),
				new Flag('installer', Text::__('Log output via installer logging.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);

		global $database_default;

		$innodb     = $in->flag('innodb');
		$utf8       = $in->flag('utf8');
		$latin      = $in->flag('latin1');
		$rebuild    = $in->flag('rebuild');
		$dynamic    = $in->flag('dynamic');
		$local      = $in->flag('local');
		$force      = $in->flag('force');
		$installer  = $in->flag('installer');
		$tableName  = trim((string) $in->setting('table'));
		$skipRaw    = trim((string) $in->setting('skip-innodb'));
		$skipTables = $skipRaw !== '' ? explode(' ', $skipRaw) : [];
		$size       = (int) $in->setting('size');

		if ($installer) {
			require_once $root . '/install/functions.php';
		}

		if ($skipTables !== [] && $tableName !== '') {
			$this->emit($installer, $out, 'ERROR: You can not specify a single table and skip tables at the same time.');

			return 1;
		}

		if (!($innodb || $utf8 || $latin)) {
			$this->emit($installer, $out, 'ERROR: Must select either UTF8, LATIN1 or InnoDB conversion.');

			return 1;
		}

		if (!$local && POLLER_ID > 1) {
			db_switch_remote_to_main();
			$this->emit($installer, $out, 'NOTE: Repairing Tables for Main Database');
		} else {
			$this->emit($installer, $out, 'NOTE: Repairing Tables for Local Database');
		}

		foreach ($skipTables as $table) {
			if (!db_table_exists($table)) {
				$this->emit($installer, $out, "ERROR: Skip Table $table does not Exist.  Can not continue.");

				return 1;
			}
		}

		$convert = $innodb ? 'InnoDB' : '';

		if ($utf8) {
			$convert .= ($convert !== '' ? ' and ' : '') . ' utf8';
		}

		$this->emit($installer, $out, "Converting Database Tables to $convert with less than '$size' Records");

		if ($innodb) {
			$engines = db_fetch_assoc('SHOW ENGINES');

			if (is_array($engines)) {
				foreach ($engines as $engine) {
					if (cacti_strtolower((string) $engine['Engine']) === 'innodb' && cacti_strtolower((string) $engine['Support']) === 'off') {
						$this->emit($installer, $out, 'InnoDB Engine is not enabled');

						return 1;
					}
				}
			}

			$filePerTable = db_fetch_row("SHOW GLOBAL VARIABLES LIKE 'innodb_file_per_table'");

			if (!is_array($filePerTable) || cacti_strtolower((string) ($filePerTable['Value'] ?? '')) !== 'on') {
				$this->emit($installer, $out, 'innodb_file_per_table not enabled');

				return 1;
			}
		}

		$tables           = $tableName !== '' ? [$tableName] : get_cacti_base_tables();
		$conversionFailed = false;

		if (is_array($tables)) {
			foreach ($tables as $table) {
				$tableData = db_fetch_row_prepared(
					'SELECT * FROM information_schema.TABLES WHERE TABLE_NAME = ? AND TABLE_SCHEMA = ?',
					[$table, $database_default]
				);

				if (!is_array($tableData) || $tableData === []) {
					$conversionFailed = true;
					$this->recordLog($installer, "FATAL: Table '$table' does not exist in database '$database_default'");

					continue;
				}

				$canConvert = $rebuild;
				$canInnoDB  = false;

				if (!$canConvert && $innodb && in_array($tableData['ENGINE'], ['MyISAM', 'Aria'], true)) {
					$canConvert = true;
					$canInnoDB  = true;
				}

				if (in_array($table, $skipTables, true)) {
					$canInnoDB = false;
				}

				if (!$canConvert && $utf8) {
					$canConvert = $tableData['TABLE_COLLATION'] !== 'utf8mb4_unicode_ci';
				}

				if (!$canConvert && $latin) {
					$canConvert = $tableData['TABLE_COLLATION'] !== 'latin1';
				}

				if ($dynamic && $tableData['ROW_FORMAT'] === 'Compact') {
					$canConvert = true;
				}

				if ($dynamic && $tableData['ROW_FORMAT'] === 'Page') {
					$canConvert = false;
				}

				// a table name cannot be bound, so only plain names are converted
				if ($canConvert && !db_is_safe_identifier($table)) {
					$this->emit($installer, $out, 'WARNING: Skipping a table whose name is not a plain identifier');

					$canConvert = false;
				}

				if ($canConvert) {
					if ((int) $tableData['TABLE_ROWS'] < $size || $force) {
						$clauses = [];

						if ($dynamic) {
							$clauses[] = 'ROW_FORMAT=Dynamic';
						}

						if ($utf8) {
							$clauses[] = 'CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
						} elseif ($latin) {
							$clauses[] = 'CONVERT TO CHARACTER SET latin1';
						}

						if ($innodb && $canInnoDB) {
							$clauses[] = 'ENGINE=InnoDB';
						}

						$sql    = implode(', ', $clauses);
						$status = db_execute("ALTER TABLE `$table` $sql");

						if ($status === false) {
							$conversionFailed = true;
							$this->emit($installer, $out, "Converting Table > '$table' Failed");
							$this->recordLog($installer, "FATAL: Conversion of Table '$table' Failed.  Command: 'ALTER TABLE `$table` $sql'");
						} else {
							$this->emit($installer, $out, "Converting Table > '$table' Successful");
						}
					} else {
						$this->emit($installer, $out, "Skipping Table > '$table' too many rows '{$tableData['TABLE_ROWS']}'");
					}
				} else {
					$this->emit($installer, $out, "Skipping Table > '$table'");
				}
			}
		}

		return $conversionFailed ? 1 : 0;
	}

	private function emit(bool $installer, CommandConsole $out, string $text): void {
		if ($installer) {
			log_install_and_file(POLLER_VERBOSITY_MEDIUM, rtrim($text), 'CONVERT', true);
		} else {
			$out->line($text);
		}
	}

	private function recordLog(bool $installer, string $text): void {
		if ($installer) {
			log_install_and_file(POLLER_VERBOSITY_MEDIUM, rtrim($text), 'CONVERT', true);
		} else {
			cacti_log($text, false, 'CONVERT');
		}
	}
}
