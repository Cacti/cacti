<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (!class_exists('SqliteColumnProbePDO')) {
	/**
	 * A sqlite PDO that answers db_column_exists(): sqlite has no SHOW
	 * COLUMNS, so the probe is read from pragma_table_info() and the caller
	 * sees the table's real columns.
	 */
	class SqliteColumnProbePDO extends PDO {
		public function prepare(string $query, array $options = []) : PDOStatement|false {
			$query = preg_replace("/^SHOW columns FROM `([^`]+)` WHERE Field = ('(?:[^']|'')*')$/i", "SELECT name FROM pragma_table_info('$1') WHERE name = $2", $query);

			return parent::prepare($query, $options);
		}
	}
}
