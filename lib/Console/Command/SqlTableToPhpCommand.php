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
use Cacti\Console\Spec\Setting;
use Cacti\Console\Text;

/**
 * Native replacement for cli/sqltable_to_php.php (developer:sql-table-to-php).
 */
final class SqlTableToPhpCommand extends VersionedCommand {
	protected const VERSION_FORMAT   = 'Cacti SQL Table to PHP Utility, Version %s, %s';
	protected const VERSION_FALLBACK = 'unknown';

	#[\Override]
	public function spec(): CommandSpec {
		return self::commandSpec(
			'developer:sql-table-to-php',
			Text::__('Generate Cacti PHP table-creation schema arrays from an existing SQL table.'),
			'sqltable_to_php',
			[
				new Setting('table', Text::__('The table to export.'), 'NAME', ''),
				new Setting('plugin', Text::__('Plugin name if generating plugin_db_changes_execute() code.'), 'NAME', ''),
				new Flag('update', Text::__('Generate db_update_table() format instead of db_table_create().')),
			]
		);
	}

	#[\Override]
	protected function execute(Invocation $in, CommandConsole $out, string $root): int {
		$rawTable = (string) $in->setting('table');

		if (trim($rawTable) === '') {
			$out->fail('You must provide a table name');

			return 1;
		}

		CactiBootstrap::bootCli($root);

		if (POLLER_ID > 1) {
			db_switch_remote_to_main();
		}

		$table  = (string) preg_replace('/[^A-Za-z0-9_]/', '', trim($rawTable));
		$plugin = (string) preg_replace('/[^A-Za-z0-9_]/', '', trim((string) $in->setting('plugin')));
		$create = !$in->flag('update');

		$out->result(rtrim(self::renderTable($table, $create, $plugin), PHP_EOL));

		return 0;
	}

	public static function renderTable(string $table, bool $create, string $plugin = ''): string {
		global $database_default;

		include_once CACTI_PATH_LIBRARY . '/database.php';

		$result = db_fetch_assoc('SHOW tables FROM `' . $database_default . '`');
		$tables = [];

		if (is_array($result) && cacti_sizeof($result)) {
			foreach ($result as $arr) {
				foreach ($arr as $t) {
					$tables[] = $t;
				}
			}
		} else {
			throw new \RuntimeException("Obtaining list of tables from $database_default");
		}

		if (!in_array($table, $tables, true)) {
			throw new \RuntimeException("Table '$table' was not found in database $database_default");
		}

		$result = db_fetch_assoc("SHOW FULL columns FROM $table");
		$pri    = [];
		$keys   = [];
		$text   = PHP_EOL . '$data = array();' . PHP_EOL;

		if (!is_array($result) || !cacti_sizeof($result)) {
			throw new \RuntimeException("Obtaining list of columns from $table");
		}

		foreach ($result as $r) {
			$text .= "\$data['columns'][] = array(";
			$text .= "'name' => '" . $r['Field'] . "'";

			if (str_contains(cacti_strtolower($r['Type']), ' unsigned')) {
				$r['Type'] = str_ireplace(' unsigned', '', $r['Type']);
				$text .= ", 'unsigned' => true";
			}

			$text .= ", 'type' => " . db_qstr($r['Type']);
			$text .= ", 'NULL' => " . (cacti_strtolower($r['Null']) === 'no' ? 'false' : 'true');

			if ($r['Default'] != '' && trim($r['Default']) !== '') {
				if ($r['Default'] === "''") {
					$r['Default'] = '';
				} elseif (str_contains($r['Default'], 'current_timestamp()')) {
					$r['Default'] = str_replace('current_timestamp()', 'CURRENT_TIMESTAMP', $r['Default']);
				}

				$text .= ", 'default' => '" . $r['Default'] . "'";
			} elseif (stripos($r['Type'], 'char') !== false) {
				$text .= ", 'default' => ''";
			}

			if (trim((string) $r['Extra']) !== '') {
				if (cacti_strtolower($r['Extra']) === 'on update current_timestamp') {
					$text .= ", 'on_update' => 'CURRENT_TIMESTAMP'";
				}

				if (cacti_strtolower($r['Extra']) === 'auto_increment') {
					$text .= ", 'auto_increment' => true";
				}
			}

			if (trim((string) $r['Comment']) !== '') {
				$text .= ", 'comment' => '" . $r['Comment'] . "'";
			}

			$text .= ');' . PHP_EOL;
		}

		$result = db_fetch_assoc("SHOW INDEX FROM $table");

		if (is_array($result) && cacti_sizeof($result)) {
			$unique_keys = [];

			foreach ($result as $r) {
				if ($r['Key_name'] === 'PRIMARY') {
					$pri[] = $r['Column_name'];
				} else {
					$keys[$r['Key_name']][$r['Seq_in_index']] = $r['Column_name'];

					if ($r['Non_unique'] == 0) {
						$unique_keys[$r['Key_name']] = $r['Key_name'];
					}
				}
			}

			if ($pri !== []) {
				if ($plugin !== '' || $create) {
					$text .= "\$data['primary'] = '" . implode('`,`', $pri) . "';" . PHP_EOL;
				} else {
					$text .= "\$data['primary'] = array('" . implode("','", $pri) . "');" . PHP_EOL;
				}
			}

			foreach ($keys as $n => $k) {
				if ($plugin !== '') {
					$text .= "\$data['keys'][] = array('name' => '$n', " .
						(isset($unique_keys[$n]) ? "'unique' => true, " : '') .
						"'columns' => '" . implode('`,`', $k) . "');" . PHP_EOL;
				} else {
					$text .= "\$data['keys'][] = array('name' => '$n', " .
						(isset($unique_keys[$n]) ? "'unique' => true, " : '') .
						"'columns' => array('" . implode("','", $k) . "'));" . PHP_EOL;
				}
			}
		}

		$result = db_fetch_row_prepared(
			'SELECT ENGINE, TABLE_COMMENT, ROW_FORMAT, CHARACTER_SET_NAME
			FROM information_schema.TABLES AS tbl
			INNER JOIN information_schema.COLLATIONS AS coll ON tbl.TABLE_COLLATION = coll.COLLATION_NAME
			WHERE TABLE_SCHEMA = ?
			AND TABLE_NAME = ?',
			[$database_default, $table]
		);

		if (is_array($result) && cacti_sizeof($result)) {
			$text .= "\$data['type'] = '" . $result['ENGINE'] . "';" . PHP_EOL;
			$text .= "\$data['charset'] = '" . $result['CHARACTER_SET_NAME'] . "';" . PHP_EOL;

			if ((string) $result['TABLE_COMMENT'] !== '') {
				$text .= "\$data['comment'] = '" . $result['TABLE_COMMENT'] . "';" . PHP_EOL;
			}

			$text .= "\$data['row_format'] = '" . $result['ROW_FORMAT'] . "';" . PHP_EOL;
		}

		if ($create) {
			if ($plugin !== '') {
				$text .= "api_plugin_db_table_create ('$plugin', '$table', \$data);" . PHP_EOL;
			} else {
				$text .= "db_table_create ('$table', \$data);" . PHP_EOL;
			}
		} else {
			$text .= "db_update_table ('$table', \$data, false);" . PHP_EOL;
		}

		return $text;
	}
}
