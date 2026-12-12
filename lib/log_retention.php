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
*/

/*
 * Retention of the user_log and rrdcheck tables.
 *
 * user_log was only ever trimmed by hand, and rrdcheck only when Boost was
 * off, so either can hold years of rows. The 1.3.0 upgrade gives both an id
 * primary key, which rebuilds the whole table. Rather than make the upgrade
 * wait for that, it sets each old table aside under log_retention_old_table()
 * and creates an empty one. A registered background process,
 * install/log_retention_copy.php, then copies back the rows still inside the
 * retention window and drops the old table. poller_maintenance.php removes
 * aged rows once a day from then on.
 */

/**
 * The tables kept to a retention window. Each entry names the column that
 * dates a row, the columns copied back after the upgrade, and the setting and
 * default that give the window in days.
 *
 * @return array<string, array{column: string, columns: array<int, string>, setting: string, default: int}> The tables
 */
function log_retention_tables() : array {
	return [
		'user_log' => [
			'column'  => 'time',
			'columns' => ['username', 'user_id', 'time', 'result', 'ip'],
			'setting' => 'user_log_retention',
			'default' => 365,
		],
		'rrdcheck' => [
			'column'  => 'test_date',
			'columns' => ['local_data_id', 'test_date', 'message'],
			'setting' => 'rrdcheck_retention',
			'default' => 7,
		],
	];
}

/**
 * The name under which the 1.3.0 upgrade sets a table aside.
 *
 * @param string $table A table from log_retention_tables()
 *
 * @return string The name of the old table
 */
function log_retention_old_table(string $table) : string {
	return $table . '_pre_1_3_0';
}

/**
 * The message shown and logged while tables are copied back in the background.
 *
 * @return string The translated message
 */
function log_retention_notice() : string {
	return __('Some background tasks that may take more time are being handled in background and will be logged in the Cacti log when complete');
}

/**
 * The retention window of a table.
 *
 * @param string $table A table from log_retention_tables()
 *
 * @return int The window in days, 0 to keep every row
 */
function log_retention_days(string $table) : int {
	$definition = log_retention_tables()[$table];
	$days       = read_config_option($definition['setting'], true);

	if (!is_numeric($days)) {
		return $definition['default'];
	}

	return max(0, (int) $days);
}

/**
 * The oldest time a row of a table is kept for.
 *
 * @param string   $table A table from log_retention_tables()
 * @param int|null $now   The current Unix time, or null for time()
 *
 * @return string|null The cutoff as Y-m-d H:i:s, or null to keep every row
 */
function log_retention_cutoff(string $table, ?int $now = null) : ?string {
	$days = log_retention_days($table);

	if ($days === 0) {
		return null;
	}

	return date('Y-m-d H:i:s', ($now ?? time()) - $days * 86400);
}

/**
 * The tables the 1.3.0 upgrade set aside and that are not yet copied back.
 *
 * @return array<int, string> The tables from log_retention_tables()
 */
function log_retention_pending_tables() : array {
	$pending = [];

	foreach (array_keys(log_retention_tables()) as $table) {
		if (db_table_exists(log_retention_old_table($table), false)) {
			$pending[] = $table;
		}
	}

	return $pending;
}

/**
 * Remove the rows of a table that are older than its retention window.
 *
 * Rows go a batch at a time, so no single statement holds its locks for long
 * on a large table.
 *
 * @param string   $table A table from log_retention_tables()
 * @param int      $batch The most rows removed by one statement
 * @param int|null $now   The current Unix time, or null for time()
 *
 * @return int The number of rows removed
 */
function log_retention_purge(string $table, int $batch = 10000, ?int $now = null) : int {
	$cutoff = log_retention_cutoff($table, $now);

	if ($cutoff === null || !db_table_exists($table, false)) {
		return 0;
	}

	$column = log_retention_tables()[$table]['column'];
	$total  = 0;

	do {
		// Ordered by the indexed date, so each statement reads only the rows it
		// removes.
		if (!db_execute_prepared('DELETE FROM `' . $table . '` WHERE `' . $column . '` < ? ORDER BY `' . $column . '` LIMIT ' . $batch, [$cutoff])) {
			break;
		}

		$removed = (int) db_affected_rows();
		$total += $removed;
	} while ($removed >= $batch);

	return $total;
}

/**
 * Copy the rows of a table that the 1.3.0 upgrade set aside back into it,
 * keeping only those inside the retention window, then drop the old table.
 *
 * The old table first gets an index on its dating column, which builds without
 * a table rebuild, so each batch reads only its own range. A batch moves every
 * row up to the time of the row after the next $batch rows: it inserts them
 * and deletes them from the old table in one transaction. Rows that share that
 * time move together, and an interrupted copy resumes where it stopped without
 * copying a row twice.
 *
 * @param string   $table A table from log_retention_tables()
 * @param int      $batch The number of rows that sets the end of a batch
 * @param int|null $now   The current Unix time, or null for time()
 *
 * @return int|false The number of rows copied, or false when a batch failed
 */
function log_retention_copy_table(string $table, int $batch = 10000, ?int $now = null) : int|false {
	$old = log_retention_old_table($table);

	if (!db_table_exists($old, false)) {
		return 0;
	}

	$definition = log_retention_tables()[$table];
	$column     = $definition['column'];
	$columns    = '`' . implode('`, `', $definition['columns']) . '`';
	// With no window, the floor is the earliest TIMESTAMP, which leaves out the
	// zero dates a strict SQL mode would refuse to insert.
	$window     = '`' . $column . '` >= ?';
	$params     = [log_retention_cutoff($table, $now) ?? '1970-01-01 00:00:01'];
	$copied     = 0;

	if (!db_index_exists($old, $column, false)) {
		db_execute('ALTER TABLE `' . $old . '` ADD INDEX `' . $column . '` (`' . $column . '`)');
	}

	do {
		$end = db_fetch_cell_prepared('SELECT `' . $column . '`
			FROM `' . $old . '`
			WHERE ' . $window . '
			ORDER BY `' . $column . '`
			LIMIT 1 OFFSET ' . $batch,
			$params);

		$last  = ($end === false || $end === null);
		$where = $window . ($last ? '' : ' AND `' . $column . '` <= ?');
		$range = ($last ? $params : [...$params, $end]);

		db_begin_transaction();

		if (!db_execute_prepared('INSERT INTO `' . $table . '` (' . $columns . ') SELECT ' . $columns . ' FROM `' . $old . '` WHERE ' . $where, $range)) {
			db_rollback_transaction();

			cacti_log(sprintf('ERROR: Unable to copy the %s rows back from %s.  The copy will be retried.', $table, $old), false, 'SYSTEM');

			return false;
		}

		$moved = (int) db_affected_rows();

		if (!db_execute_prepared('DELETE FROM `' . $old . '` WHERE ' . $where, $range)) {
			db_rollback_transaction();

			cacti_log(sprintf('ERROR: Unable to copy the %s rows back from %s.  The copy will be retried.', $table, $old), false, 'SYSTEM');

			return false;
		}

		db_commit_transaction();

		$copied += $moved;
	} while (!$last);

	db_execute('DROP TABLE `' . $old . '`');

	cacti_log(sprintf('NOTE: Background upgrade task complete.  Copied %d %s rows inside the retention window back from %s and removed it.', $copied, $table, $old), false, 'SYSTEM');

	return $copied;
}

/**
 * Copy back every table the 1.3.0 upgrade set aside, as the registered
 * process that log_retention_launch_copy() starts.
 *
 * @param int $batch The number of rows that sets the end of a batch
 *
 * @return bool false when another copy is running or a table failed to copy
 */
function log_retention_copy_pending(int $batch = 10000) : bool {
	// A copy that outlives a day is ended by the next one, which resumes it.
	if (!register_process_start('log_retention', 'copy', 0, 86400)) {
		return false;
	}

	$success = true;

	foreach (log_retention_pending_tables() as $table) {
		if (log_retention_copy_table($table, $batch) === false) {
			$success = false;
		}
	}

	unregister_process('log_retention', 'copy', 0);

	return $success;
}

/**
 * Start the background copy while a table the 1.3.0 upgrade set aside remains.
 *
 * The started process exits at once when another copy is still running.
 *
 * @return bool true when a copy was started
 */
function log_retention_launch_copy() : bool {
	if (log_retention_pending_tables() === []) {
		return false;
	}

	$configured = (string) read_config_option('path_php_binary');

	// Without a configured binary, a web request would start its own SAPI, not
	// the CLI. Maintenance, which runs from the CLI, starts the copy instead.
	return ($configured !== '' || PHP_SAPI === 'cli')
		&& exec_background_process(poller_php_binary($configured), ['-q', CACTI_PATH_INSTALL . '/log_retention_copy.php']);
}

/**
 * Keep user_log and rrdcheck to their retention windows.
 *
 * Every run starts the background copy while one is still needed. Once a day,
 * the rows older than each table's window are removed.
 *
 * @param int|null $now The current Unix time, or null for time()
 *
 * @return void
 */
function log_retention_maintenance(?int $now = null) : void {
	$now ??= time();

	log_retention_launch_copy();

	if ($now - (int) read_config_option('log_retention_lastrun', true) < 86400) {
		return;
	}

	set_config_option('log_retention_lastrun', $now);

	foreach (array_keys(log_retention_tables()) as $table) {
		$removed = log_retention_purge($table, 10000, $now);

		if ($removed > 0) {
			cacti_log(sprintf('MAINT: Removed %d %s rows older than %d days', $removed, $table, log_retention_days($table)), false, 'SYSTEM', POLLER_VERBOSITY_LOW);
		}
	}
}
