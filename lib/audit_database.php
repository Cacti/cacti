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
 | Cacti: The Complete RRDTool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * The Audit Log tables (audit_log, audit_syslog_delivery and
 * audit_user_log_state) and the user_log indexes that authentication
 * auditing reads through are created by cacti.sql and by the 1.3.0 upgrade.
 * This file holds the runtime checks against that schema.
 */

/**
 * Determines whether both user_log indexes used by the per-cycle
 * authentication queries (audit_time, audit_result_time) currently exist on
 * the local database. Called from audit_poll_user_log() before activating
 * authentication auditing, and from audit_enforce_syslog_settings_request()
 * before allowing it to be enabled.
 *
 * @param mixed $cnn_id Must be false (local database); any other value
 *                      causes this function to report unavailable.
 *
 * @return bool True when user_log exists and both indexes are present.
 */
function audit_user_log_indexes_available(mixed $cnn_id = false): bool {
	return $cnn_id === false &&
		db_table_exists('user_log', false, $cnn_id) &&
		db_index_exists('user_log', 'audit_time', false, $cnn_id) &&
		db_index_exists('user_log', 'audit_result_time', false, $cnn_id);
}

/**
 * Determines whether user_log still identifies a row by the
 * (username, user_id, time) tuple that the deduplication state in
 * audit_user_log_state relies on, so a future schema change is detected
 * rather than silently mis-deduplicating events. Cacti 1.3.0 keys user_log
 * on an auto_increment id and keeps that tuple as the username_user_id_time
 * index; earlier releases used it as the primary key.
 *
 * Called from audit_poll_user_log() and from
 * audit_enforce_syslog_settings_request() before allowing authentication
 * auditing to be enabled.
 *
 * @param mixed $cnn_id The remote connection id to check against, or
 *                      false for the local database; defaults to false.
 *
 * @return bool True when user_log carries the expected identity tuple.
 */
function audit_user_log_identity_supported(mixed $cnn_id = false): bool {
	$columns = db_fetch_assoc_prepared('SELECT INDEX_NAME, COLUMN_NAME
		FROM information_schema.STATISTICS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		AND INDEX_NAME IN (?, ?)
		ORDER BY INDEX_NAME, SEQ_IN_INDEX',
		['user_log', 'PRIMARY', 'username_user_id_time'], true, $cnn_id);

	if (!is_array($columns)) {
		return false;
	}

	$indexes = [];

	foreach ($columns as $column) {
		$indexes[$column['INDEX_NAME']][] = $column['COLUMN_NAME'];
	}

	foreach ($indexes as $index_columns) {
		if ($index_columns === ['username', 'user_id', 'time']) {
			return true;
		}
	}

	return false;
}
