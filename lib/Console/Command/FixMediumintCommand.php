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
use Cacti\Console\Text;

/**
 * Native replacement for cli/fix_mediumint.php (database:fix-mediumint).
 */
final class FixMediumintCommand extends VersionedCommand {
	protected const VERSION_FORMAT = 'Cacti Fix Database Range Issue, Version %s, %s';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'database:fix-mediumint',
			Text::__('Increase mediumint Cacti ID columns to unsigned int(10).'),
			'fix_mediumint',
			[
				new Flag('local', Text::__('Perform the action on the local remote collector database.')),
				CommandOptions::debug(),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		CactiBootstrap::bootCli($root);
		ini_set('max_execution_time', '0');

		$local = $in->flag('local');
		$debug = $in->flag('debug');

		if (!$local && POLLER_ID > 1) {
			db_switch_remote_to_main();
			$out->line('NOTE: Fixing MediumInt Columns for Main Database');
		} else {
			$out->line('NOTE: Fixing MediumInt Columns for Local Database');
		}

		$total = $this->fixMediumintColumns($debug, $out);
		$out->result("NOTE: Column widths adjusted on $total Tables!");

		return 0;
	}

	private function fixMediumintColumns(bool $debug, CommandConsole $out): int {
		$total  = 0;
		$tables = [
			'data_input_data'                => 'data_template_data_id',
			'data_template_data'             => 'id, local_data_template_data_id, local_data_id',
			'data_template_rrd'              => 'id, local_data_template_rrd_id, local_data_id',
			'graph_local'                    => 'id',
			'data_local'                     => 'id',
			'data_source_purge_action'       => 'local_data_id',
			'data_source_purge_temp'         => 'local_data_id',
			'data_source_stats_daily'        => 'local_data_id',
			'data_source_stats_hourly'       => 'local_data_id',
			'data_source_stats_hourly_cache' => 'local_data_id',
			'data_source_stats_hourly_last'  => 'local_data_id',
			'data_source_stats_monthly'      => 'local_data_id',
			'data_source_stats_weekly'       => 'local_data_id',
			'data_source_stats_yearly'       => 'local_data_id',
			'graph_templates_graph'          => 'id, local_graph_id, local_graph_template_graph_id',
			'graph_template_input_defs'      => 'graph_template_item_id',
			'graph_templates_item'           => 'id, local_graph_template_item_id, local_graph_id, task_item_id',
			'graph_tree_items'               => 'local_graph_id',
			'poller_item'                    => 'local_data_id',
			'poller_output'                  => 'local_data_id',
			'poller_output_boost'            => 'local_data_id',
			'poller_output_realtime'         => 'local_data_id',
			'settings_tree'                  => 'graph_tree_item_id',
			'snmp_query_graph_rrd'           => 'data_template_rrd_id',
		];

		$knownColumns = ['graph_id' => 'graph_id', 'data_id' => 'data_id'];

		foreach ($tables as $table => $columnsCsv) {
			$fields = array_map('trim', explode(',', $columnsCsv));

			if ($this->updateColumns($table, $fields, $knownColumns, $debug, $out)) {
				$total++;
			}
		}

		$otherTables = db_fetch_assoc('SHOW TABLES');

		if (!is_array($otherTables)) {
			return $total;
		}

		foreach ($otherTables as $t) {
			$table = (string) reset($t);

			if (array_key_exists($table, $tables) || !db_is_safe_identifier($table)) {
				continue;
			}

			if ($this->updateColumns($table, array_values($knownColumns), $knownColumns, $debug, $out, true)) {
				$total++;
			}
		}

		return $total;
	}

	/**
	 * @param list<string>          $fields
	 * @param array<string, string> $knownColumns
	 * @param bool                  $onlyMediumint True for a table outside Cacti's list, which may keep its own wider or signed id columns.
	 */
	private function updateColumns(string $table, array $fields, array &$knownColumns, bool $debug, CommandConsole $out, bool $onlyMediumint = false): bool {
		$identifier = db_format_qualified_identifier($table);

		if ($identifier === false) {
			return false;
		}

		// SHOW COLUMNS preserves SQL NULL defaults on both MySQL and MariaDB.
		$rows = db_fetch_assoc('SHOW COLUMNS FROM ' . $identifier);

		if (!is_array($rows)) {
			return false;
		}

		$columns = array_column($rows, null, 'Field');
		$clauses = [];
		$values  = [];

		foreach (array_intersect($fields, array_keys($columns)) as $field) {
			$attribs = $columns[$field];

			if ($onlyMediumint && !str_contains((string) $attribs['Type'], 'mediumint')) {
				if ($debug) {
					$out->line("DEBUG: Column $field in Table $table is not a mediumint.");
				}

				continue;
			}

			if (str_contains((string) $attribs['Type'], 'int(10) unsigned') && !str_contains((string) $attribs['Type'], 'mediumint')) {
				if ($debug) {
					$out->line("DEBUG: Column $field in Table $table already converted.");
				}

				continue;
			}

			if ($field !== 'id') {
				$knownColumns[$field] = $field;
			}

			$clauses[] = $this->buildModifyColumn($field, $attribs, $values);
		}

		if ($clauses === []) {
			return false;
		}

		if ($debug) {
			$out->line("DEBUG: Updating Table $table.");
		}

		return (bool) db_execute_prepared('ALTER TABLE ' . $identifier . ' ' . implode(', ', $clauses), $values);
	}

	/**
	 * @param array<string, mixed> $attribs
	 * @param list<string>         $values
	 */
	private function buildModifyColumn(string $column, array $attribs, array &$values): string {
		$column = db_format_qualified_identifier($column);

		if (cacti_strtolower((string) $attribs['Extra']) === 'auto_increment') {
			return "MODIFY COLUMN $column int(10) unsigned NOT NULL AUTO_INCREMENT";
		}

		$default = (string) ($attribs['Default'] ?? '');

		if ($default !== '') {
			$values[] = $default;

			return "MODIFY COLUMN $column int(10) unsigned NOT NULL DEFAULT ?";
		}

		if (($attribs['Null'] ?? '') === 'NO') {
			return "MODIFY COLUMN $column int(10) unsigned NOT NULL";
		}

		return "MODIFY COLUMN $column int(10) unsigned DEFAULT NULL";
	}
}
