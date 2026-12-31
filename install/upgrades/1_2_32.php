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

/**
 * Handles the upgrade to 1.2.32. Used as part of Cacti's install functionality.
 *
 * @return void No value is returned.
 */
function upgrade_to_1_2_32() {
	/* #7728 landed these columns in cacti.sql and in upgrade_to_1_2_31() after
	 * 1.2.31 had already shipped. Installs sitting on 1.2.31 never re-run that
	 * file. db_install_add_column() is a no-op when the column exists, so
	 * 1.2.30 -> 1.2.32 is safe. */
	if (!db_table_exists('poller_output_boost_processes')) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `poller_output_boost_processes` (
			`sock_int_value` bigint(20) unsigned NOT NULL auto_increment,
			`status` varchar(255) default NULL,
			PRIMARY KEY (`sock_int_value`))
			ENGINE=MEMORY");
	} else {
		db_install_execute('TRUNCATE TABLE poller_output_boost_processes');
	}

	db_install_add_column('poller_output_boost_processes', array('name' => 'run_id', 'type' => 'char(32)', 'NULL' => false, 'default' => '', 'after' => 'sock_int_value'));
	db_install_add_column('poller_output_boost_processes', array('name' => 'child_id', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'run_id'));
	db_install_add_key('poller_output_boost_processes', 'UNIQUE', 'run_child', array('run_id', 'child_id'));

	/* the process registry is replaced by an empty InnoDB table rather than converted in place,
	 * so a cluster's nodes do not carry their own MEMORY rows into a replicated table; while a
	 * Boost run is registered in it the table is kept, and a later registration replaces it */
	if (function_exists('cacti_process_registry_ensure_table')) {
		cacti_process_registry_ensure_table();
	}

	/* the database connection of each registered process, so a process killed for running too
	 * long does not leave its statement running on the server; the column is in the table that
	 * replaced a MEMORY one, and is added here if that replacement was not made */
	db_install_add_column('processes', array('name' => 'connection_id', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'timeout'));

	/* a pid only identifies a process on the host that registered it */
	db_install_add_column('processes', array('name' => 'hostname', 'type' => 'varchar(100)', 'NULL' => false, 'default' => '', 'after' => 'last_update'));

	/* how a Device's Stream data combines with its own availability check, and whether, as of when, that data arrives */
	db_install_add_column('host', array('name' => 'stream_availability', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'availability_method'));
	db_install_add_column('host', array('name' => 'stream_state', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'stream_availability'));
	db_install_add_column('host', array('name' => 'stream_state_time', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'stream_state'));

	/* the attempts to send a scheduled report again after its mail failed, and the time of the next one */
	db_install_add_column('reports', array('name' => 'retry_count', 'type' => 'tinyint(3)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'lastsent'));
	db_install_add_column('reports', array('name' => 'retry_time', 'type' => 'bigint(20)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'retry_count'));

	upgrade_1_2_32_schema_alignment();

	upgrade_1_2_32_boost_tables();

	upgrade_1_2_32_input_data();

	upgrade_1_2_32_admin_notifications();
}

/**
 * Creates the Administrative Notification tables, registers the known core
 * Notification Patterns, and moves the debounce state of each notification
 * out of the settings table.
 *
 * @return void
 */
function upgrade_1_2_32_admin_notifications() {
	/* asked directly, as an earlier lookup in this process may have cached the table as missing */
	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications'")) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `admin_notifications` (
			`id` int(10) unsigned NOT NULL AUTO_INCREMENT,
			`pattern` varchar(255) NOT NULL DEFAULT '',
			`match_type` varchar(10) NOT NULL DEFAULT 'exact',
			`name` varchar(128) NOT NULL DEFAULT '',
			`source` varchar(64) NOT NULL DEFAULT 'core',
			`enabled` char(2) NOT NULL DEFAULT 'on',
			`frequency` int(10) NOT NULL DEFAULT '0',
			`custom` char(2) NOT NULL DEFAULT '',
			`discovered` char(2) NOT NULL DEFAULT '',
			`last_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`last_sent` int(10) unsigned NOT NULL DEFAULT '0',
			`total_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`total_sent` int(10) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`id`),
			UNIQUE KEY `pattern_match_type` (`pattern`, `match_type`),
			KEY `source` (`source`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic
			COMMENT='Administrative Notification Patterns, their settings and totals'");
	} else {
		/* a database that ran an earlier build of this release */
		db_install_add_column('admin_notifications', array('name' => 'discovered', 'type' => 'char(2)', 'NULL' => false, 'default' => '', 'after' => 'custom'));
	}

	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'")) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `admin_notifications_state` (
			`hash` char(32) NOT NULL DEFAULT '',
			`notification_id` int(10) unsigned NOT NULL DEFAULT '0',
			`instance` varchar(1024) NOT NULL DEFAULT '',
			`last_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`last_sent` int(10) unsigned NOT NULL DEFAULT '0',
			`pending_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`pending_sent` int(10) unsigned NOT NULL DEFAULT '0',
			`recovery_generation` int(10) unsigned NOT NULL DEFAULT '0',
			`recovery_logged` int(10) unsigned NOT NULL DEFAULT '0',
			`recovery_sent` int(10) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`hash`),
			KEY `notification_id` (`notification_id`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic
			COMMENT='Each id an Administrative Notification Pattern matched, and when it was last sent'");
	} else {
		/* a database that ran an earlier build of this release */
		db_install_add_column('admin_notifications_state', array('name' => 'instance', 'type' => 'varchar(1024)', 'NULL' => false, 'default' => '', 'after' => 'notification_id'));
		db_install_add_column('admin_notifications_state', array('name' => 'last_logged', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'instance'));
		db_install_add_column('admin_notifications_state', array('name' => 'pending_logged', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'last_sent'));
		db_install_add_column('admin_notifications_state', array('name' => 'pending_sent', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'pending_logged'));
		db_install_add_column('admin_notifications_state', array('name' => 'recovery_generation', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'pending_sent'));
		db_install_add_column('admin_notifications_state', array('name' => 'recovery_logged', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'recovery_generation'));
		db_install_add_column('admin_notifications_state', array('name' => 'recovery_sent', 'type' => 'int(10)', 'unsigned' => true, 'NULL' => false, 'default' => '0', 'after' => 'recovery_logged'));
	}

	if (!db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_receipts'")) {
		db_install_execute("CREATE TABLE IF NOT EXISTS `admin_notifications_receipts` (
			`poller_id` int(10) unsigned NOT NULL DEFAULT '0',
			`hash` char(32) NOT NULL DEFAULT '',
			`generation` int(10) unsigned NOT NULL DEFAULT '0',
			`received` int(10) unsigned NOT NULL DEFAULT '0',
			PRIMARY KEY (`poller_id`, `hash`))
			ENGINE=InnoDB
			ROW_FORMAT=Dynamic
			COMMENT='The last batch of each notification instance a Remote Data Collector sent on recovery'");
	}

	/* an installer loads lib/functions.php; a partial bootstrap only creates the tables */
	if (!function_exists('admin_notification_register_known')) {
		return;
	}

	if (!admin_notifications_available(true)) {
		return;
	}

	/* registered with installer statements, so a failure is recorded against the upgrade */
	foreach (admin_notification_known() as $pattern => $details) {
		list($text, $match_type) = admin_notification_parse_pattern($pattern);

		$exists = db_fetch_cell_prepared('SELECT COUNT(*)
			FROM admin_notifications
			WHERE pattern = ?
			AND match_type = ?',
			array($text, $match_type));

		if (!$exists) {
			db_install_execute('INSERT INTO admin_notifications
				(pattern, match_type, name, source, frequency)
				VALUES (?, ?, ?, "core", ?)',
				array($text, $match_type, $details[0], $details[1]));
		}
	}

	$debounces = db_install_fetch_assoc('SELECT name, value
		FROM settings
		WHERE name LIKE "debounce\_%"', array(), false);

	/* each recoverable id, with the settings it is moved from */
	$migrated = array();
	$obsolete = array();

	foreach ($debounces['data'] ?? array() as $debounce) {
		$id        = '';
		$last_sent = 0;
		$frequency = 7200;

		if (is_numeric($debounce['value'])) {
			/* the setting name of an older release holds the id, unless it was an md5 */
			$id        = substr($debounce['name'], strlen('debounce_'));
			$last_sent = (int) $debounce['value'];

			if (preg_match('/^[a-f0-9]{32}$/', $id)) {
				$id = '';
			}
		} else {
			$state = json_decode((string) $debounce['value'], true);

			if (is_array($state)) {
				$id        = (string) ($state['id'] ?? '');
				$last_sent = (int) ($state['timestamp'] ?? 0);
				$frequency = (int) ($state['frequency'] ?? 7200);
			}
		}

		/* nothing can be recovered from it */
		if ($id === '' || $last_sent <= 0) {
			$obsolete[] = $debounce['name'];

			continue;
		}

		/* an id stored under both the legacy and the md5 name keeps its newest send */
		if (!isset($migrated[$id])) {
			$migrated[$id] = array('last_sent' => 0, 'frequency' => 7200, 'settings' => array());
		}

		$migrated[$id]['settings'][] = $debounce['name'];

		if ($migrated[$id]['last_sent'] < $last_sent) {
			$migrated[$id]['last_sent'] = $last_sent;
			$migrated[$id]['frequency'] = max(0, $frequency);
		}
	}

	/* the LDAP and Boost failure timers that Admin Notifications replaces */
	$timers = array(
		'ldap_search_account_alert' => array('ldap_search_account', 3600),
		'boost_failure_last_alert'  => array('boost_failure:queue', 86400),
	);

	foreach ($timers as $setting => $timer) {
		$value = db_fetch_cell_prepared('SELECT value FROM settings WHERE name = ?', array($setting));

		if ($value === false || $value === null) {
			continue;
		}

		if (!is_numeric($value) || $value <= 0) {
			$obsolete[] = $setting;

			continue;
		}

		if (!isset($migrated[$timer[0]])) {
			$migrated[$timer[0]] = array('last_sent' => 0, 'frequency' => $timer[1], 'settings' => array());
		}

		$migrated[$timer[0]]['settings'][] = $setting;
		$migrated[$timer[0]]['last_sent']   = max($migrated[$timer[0]]['last_sent'], (int) $value);
	}

	foreach ($migrated as $id => $state) {
		$notification = admin_notification_find($id);

		if (!cacti_sizeof($notification)) {
			list($text, $match_type) = admin_notification_parse_pattern($id);

			db_install_execute('INSERT INTO admin_notifications
				(pattern, match_type, name, source, frequency, discovered)
				VALUES (?, ?, "Discovered Debounce", "unknown", ?, "on")',
				array($text, $match_type, $state['frequency']));

			$notification = admin_notification_find($id);
		}

		/* keep the settings, so that a later run can move them */
		if (!cacti_sizeof($notification)) {
			continue;
		}

		$hash = admin_notification_hash($id);

		/* one moved by an earlier run is not counted again */
		$imported = !db_fetch_cell_prepared('SELECT COUNT(*)
			FROM admin_notifications_state
			WHERE hash = ?',
			array($hash));

		/* the instance and its counters are written together, so a retry neither loses nor repeats them */
		if (!db_begin_transaction()) {
			continue;
		}

		if ($imported) {
			$status = db_install_execute('INSERT INTO admin_notifications_state
				(hash, notification_id, instance, last_logged, last_sent)
				VALUES (?, ?, ?, ?, ?)',
				array($hash, $notification['id'], substr($id, 0, 1024), $state['last_sent'], $state['last_sent']));
		} else {
			$status = db_install_execute('UPDATE admin_notifications_state
				SET last_sent = GREATEST(last_sent, ?), last_logged = GREATEST(last_logged, ?)
				WHERE hash = ?',
				array($state['last_sent'], $state['last_sent'], $hash));
		}

		if ($status == DB_STATUS_SUCCESS) {
			$status = db_install_execute('UPDATE admin_notifications
				SET last_sent = GREATEST(last_sent, ?),
					last_logged = GREATEST(last_logged, ?),
					total_sent = total_sent + ?,
					total_logged = total_logged + ?
				WHERE id = ?',
				array($state['last_sent'], $state['last_sent'], $imported ? 1 : 0, $imported ? 1 : 0, $notification['id']));
		}

		/* the settings hold the only copy until the commit succeeded */
		if ($status == DB_STATUS_SUCCESS && db_commit_transaction()) {
			$obsolete = array_merge($obsolete, $state['settings']);
		} else {
			db_rollback_transaction();
		}
	}

	foreach (array_unique($obsolete) as $setting) {
		db_install_execute('DELETE FROM settings WHERE name = ?', array($setting));
	}
}
/**
 * Brings older databases in line with cacti.sql where it changed without an
 * upgrade step: the redundant data_input_field_id index 1.2.31 installed, the
 * last_updated columns a server with explicit_defaults_for_timestamp created
 * nullable from the old definitions, and the ON UPDATE clause that made
 * aggregate_graphs.created track the last change before 1.2.31.  Boost's
 * work table of older releases is dropped so that it is recreated with the
 * run columns, see upgrade_1_2_32_boost_work_table().
 *
 * @return void
 */
function upgrade_1_2_32_schema_alignment() {
	if (db_table_exists('poller_output_boost_local_data_ids')) {
		upgrade_1_2_32_boost_work_table();
	}

	if (db_table_exists('data_input_data')) {
		db_install_drop_key('data_input_data', 'KEY', 'data_input_field_id');
	}

	foreach (array('host', 'host_snmp_cache', 'poller_command', 'poller_item') as $table) {
		if (!db_table_exists($table)) {
			continue;
		}

		$column = db_fetch_row("SHOW COLUMNS FROM `$table` LIKE 'last_updated'");

		if (!cacti_sizeof($column) || strtoupper($column['Null']) != 'YES') {
			continue;
		}

		db_install_execute("UPDATE `$table`
			SET last_updated = CURRENT_TIMESTAMP
			WHERE last_updated IS NULL");

		db_install_execute("ALTER TABLE `$table`
			MODIFY COLUMN `last_updated` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");
	}

	if (db_table_exists('aggregate_graphs')) {
		$column = db_fetch_row("SHOW COLUMNS FROM `aggregate_graphs` LIKE 'created'");

		if (cacti_sizeof($column) && stripos($column['Extra'], 'on update') !== false) {
			db_install_execute('ALTER TABLE `aggregate_graphs`
				MODIFY COLUMN `created` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP');
		}
	}
}

/**
 * Drops a poller_output_boost_local_data_ids that does not have the cacti.sql
 * definition, so that upgrade_1_2_32_boost_tables() creates it again.  Its
 * CREATE TABLE IF NOT EXISTS would keep the MEMORY table of 1.2.30 and older,
 * or one an earlier build of this release left partly converted.
 *
 * The rows only hold the data source assignments of the Boost run in
 * progress: poller_boost.php drops and recreates the table each time it
 * stages an archive, and nothing reads it between runs.  A running master or
 * child, including one still running the code of the release upgraded from,
 * does read it, so the table is only dropped while the archive lifecycle lock
 * a draining master holds is free and no Boost process is registered within
 * its timeout.  Otherwise it is left alone, and the next Boost run recreates
 * it with the cacti.sql definition before it stages any work.
 *
 * @return void
 */
function upgrade_1_2_32_boost_work_table() {
	if (upgrade_1_2_32_boost_work_table_current()) {
		return;
	}

	/* the lock of boost_acquire_archive_lifecycle_lock(), lib/boost.php is not loaded here */
	$locked  = db_fetch_cell("SELECT GET_LOCK('boost.archive.lifecycle', 0)");
	$running = !$locked;

	if ($locked && db_table_exists('processes')) {
		$processes = db_fetch_cell("SELECT COUNT(*)
			FROM processes
			WHERE tasktype = 'boost'
			AND UNIX_TIMESTAMP(started) + IFNULL(timeout, 300) > UNIX_TIMESTAMP()");

		/* a failed lookup returns false, so only a counted zero means Boost is idle */
		$running = !is_numeric($processes) || $processes > 0;
	}

	if ($running) {
		cacti_log('NOTE: Boost is running, its next run recreates poller_output_boost_local_data_ids', false, 'UPGRADE');
	} else {
		db_install_drop_table('poller_output_boost_local_data_ids');
	}

	if ($locked) {
		db_fetch_cell("SELECT RELEASE_LOCK('boost.archive.lifecycle')");
	}
}

/**
 * Whether poller_output_boost_local_data_ids has the engine, columns and keys
 * of cacti.sql.  Integer display widths are ignored, as MySQL 8 does not
 * report them.
 *
 * @return bool True when the table matches cacti.sql.
 */
function upgrade_1_2_32_boost_work_table_current() {
	$table = 'poller_output_boost_local_data_ids';

	$engine = db_fetch_cell_prepared('SELECT ENGINE
		FROM information_schema.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?',
		array($table));

	if (strcasecmp((string) $engine, 'InnoDB') != 0) {
		return false;
	}

	$columns = db_fetch_assoc_prepared('SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT
		FROM information_schema.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		ORDER BY ORDINAL_POSITION',
		array($table));

	$shape = array();

	foreach ((is_array($columns) ? $columns : array()) as $column) {
		$shape[] = implode(' ', array(
			$column['COLUMN_NAME'],
			preg_replace('/int\(\d+\)/', 'int', strtolower($column['COLUMN_TYPE'])),
			$column['IS_NULLABLE'] == 'NO' ? 'NOT NULL' : 'NULL',
			upgrade_1_2_32_column_default($column['COLUMN_DEFAULT']),
		));
	}

	$expected = array(
		"run_id char(32) NOT NULL DEFAULT ''",
		"local_data_id int unsigned NOT NULL DEFAULT '0'",
		"process_handler int unsigned NOT NULL DEFAULT '0'",
		"range_handler bigint unsigned NOT NULL DEFAULT '0'",
		"archive_rows bigint unsigned NOT NULL DEFAULT '0'",
	);

	if ($shape !== $expected) {
		return false;
	}

	$keys = db_fetch_assoc_prepared('SELECT INDEX_NAME, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS key_columns
		FROM information_schema.STATISTICS
		WHERE TABLE_SCHEMA = DATABASE()
		AND TABLE_NAME = ?
		GROUP BY INDEX_NAME',
		array($table));

	$keys = is_array($keys) ? array_column($keys, 'key_columns', 'INDEX_NAME') : array();

	return $keys == array(
		'PRIMARY'         => 'run_id,local_data_id',
		'process_handler' => 'run_id,process_handler,range_handler,local_data_id',
	);
}

/**
 * The default of an information_schema column as it is written in a CREATE
 * TABLE.  MariaDB reports a string default quoted, such as '', and MySQL 8
 * unquoted; a column without a default reports NULL, which must not compare
 * equal to an empty string default.
 *
 * @param string|null $default The COLUMN_DEFAULT information_schema reports.
 * @return string The default clause, or 'NO DEFAULT'.
 */
function upgrade_1_2_32_column_default($default) {
	if ($default === null) {
		return 'NO DEFAULT';
	}

	$default = (string) $default;

	if (strlen($default) >= 2 && $default[0] == "'" && substr($default, -1) == "'") {
		$default = substr($default, 1, -1);
	}

	return "DEFAULT '$default'";
}

/**
 * Removes input data that no data source can use.  cacti.sql shipped SNMP
 * input data for data templates it did not include, and a data template
 * created later with one of those ids inherited it; Export Templates then
 * wrote references to fields the export did not define.  A row is kept only
 * when its data template exists and its field belongs to that template's own
 * data input method.  Databases without the tables, such as partial test
 * schemas, are left alone.
 *
 * @return void
 */
function upgrade_1_2_32_input_data() {
	foreach (array('data_input_data', 'data_input_fields', 'data_template_data') as $table) {
		if (!db_table_exists($table)) {
			return;
		}
	}

	db_install_execute('DELETE FROM data_input_data
		WHERE NOT EXISTS (
			SELECT 1
			FROM data_template_data AS dtd
			INNER JOIN data_input_fields AS dif
			ON dif.data_input_id = dtd.data_input_id
			WHERE dtd.id = data_input_data.data_template_data_id
			AND dif.id = data_input_data.data_input_field_id
		)');
}

/**
 * Keep the migration and the repair of an already-stamped release on the same
 * cacti.sql definitions. Silent repair avoids writing an unrelated upgrade log.
 *
 * @param bool $log Record statements in the current upgrade log.
 * @return bool True when both tables are available.
 */
function upgrade_1_2_32_boost_tables($log = true) {
	$local_ids = db_install_execute("CREATE TABLE IF NOT EXISTS `poller_output_boost_local_data_ids` (
		`run_id` char(32) NOT NULL default '',
		`local_data_id` int(10) unsigned NOT NULL default '0',
		`process_handler` int(10) unsigned NOT NULL default '0',
		`range_handler` bigint(20) unsigned NOT NULL default '0',
		`archive_rows` bigint(20) unsigned NOT NULL default '0',
		PRIMARY KEY (`run_id`, `local_data_id`),
		KEY `process_handler` (`run_id`, `process_handler`, `range_handler`, `local_data_id`))
		ENGINE=InnoDB ROW_FORMAT=Dynamic", array(), $log);

	$failures = db_install_execute("CREATE TABLE IF NOT EXISTS `poller_output_boost_failures` (
		`local_data_id` int(10) unsigned NOT NULL,
		`generation` char(32) NOT NULL default '',
		`rrd_path` varchar(255) NOT NULL default '',
		`rrd_template` text NOT NULL,
		`update_values` mediumtext NOT NULL,
		`latest_sample` bigint(20) unsigned NOT NULL default '0',
		`sample_count` int(10) unsigned NOT NULL default '0',
		`retry_count` smallint(5) unsigned NOT NULL default '0',
		`first_failed` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`last_failed` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`next_retry` timestamp NOT NULL default CURRENT_TIMESTAMP,
		`last_error` varchar(512) NOT NULL default '',
		PRIMARY KEY (`local_data_id`),
		KEY `next_retry` (`next_retry`))
		ENGINE=InnoDB ROW_FORMAT=Dynamic", array(), $log);

	return $local_ids != DB_STATUS_ERROR && $failures != DB_STATUS_ERROR;
}
