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
 * Determines whether user_log identifies each row by an id, which the
 * deduplication state in audit_user_log_state is keyed on.  Cacti 1.3.0 keys
 * user_log on an auto_increment id; the earlier (username, user_id, time) key
 * could hold only one row per user and second.
 *
 * Called from audit_poll_user_log() and from
 * audit_enforce_syslog_settings_request() before allowing authentication
 * auditing to be enabled.
 *
 * @param mixed $cnn_id The remote connection id to check against, or
 *                      false for the local database; defaults to false.
 *
 * @return bool True when user_log is keyed on its id column.
 */
function audit_user_log_identity_supported(mixed $cnn_id = false): bool {
	$columns = db_fetch_assoc_prepared('SELECT COLUMN_NAME
		FROM information_schema.STATISTICS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		AND INDEX_NAME = ?
		ORDER BY SEQ_IN_INDEX',
		['user_log', 'PRIMARY'], true, $cnn_id);

	return is_array($columns) && array_column($columns, 'COLUMN_NAME') === ['id'];
}
