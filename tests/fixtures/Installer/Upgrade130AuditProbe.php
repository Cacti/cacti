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
 * Runs the 1.3.0 adoption of the Audit plugin against an in-memory database
 * for Upgrade130AuditTest.  Upgrades run as the installer, which keeps
 * db_table_exists() from caching a table a scenario renames; IN_CACTI_INSTALL
 * cannot be undefined, so it is defined in this process and not in the suite.
 *
 * Usage: php Upgrade130AuditProbe.php rename|replace_empty|keep_both|keep_family|orphans|interrupted|rename_error|count_error|child_count_error|event_time_zones|time_repairs|drop_error|settings_error|realms_error|settings|realms|realms_removed|repair_errors|delete_error
 */

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

define('IN_CACTI_INSTALL', true);

$root = dirname(__DIR__, 3);
// Credits the upgrade to the changed-line coverage gates when they run this probe
require_once $root . '/tests/Helpers/RequestCoverage.php';
require $root . '/tests/bootstrap-unit.php';
require_once $root . '/tests/Helpers/FakeMySQLPDO.php';
require_once CACTI_PATH_BASE . '/install/functions.php';
require_once CACTI_PATH_BASE . '/install/upgrades/1_3_0.php';

/**
 * Translates the MySQL statements of the table rename that FakeMySQLPDO
 * leaves alone.
 */
class Upgrade130AuditPDO extends FakeMySQLPDO {
	/** Renames to allow before the rest fail, as an interrupted upgrade would */
	public static int $renames_allowed = PHP_INT_MAX;

	/** Fail those renames with an SQL error, which the installer only records */
	public static bool $renames_error = false;

	/** The table whose row count fails with an SQL error */
	public static string $count_error = '';

	/** Text of a query that fails with an SQL error */
	public static string $query_error = '';

	public function prepare(string $query, array $options = []): PDOStatement|false {
		return parent::prepare($this->rename($query), $options);
	}

	public function query(string $statement, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
		return $fetchMode === null
			? parent::query($this->rename($statement))
			: parent::query($this->rename($statement), $fetchMode, ...$fetchModeArgs);
	}

	private function rename(string $sql): string {
		if ((self::$count_error !== '' && trim($sql) === 'SELECT COUNT(*) FROM `' . self::$count_error . '`')
			|| (self::$query_error !== '' && str_contains($sql, self::$query_error))) {
			// Prepares, then overflows on execute
			return 'SELECT abs(-9223372036854775808)';
		}

		if (preg_match('/^RENAME TABLE `(\w+)` TO `(\w+)`$/', trim($sql), $matches)) {
			if (self::$renames_allowed-- <= 0) {
				if (self::$renames_error) {
					// Prepares, then fails on execute with a duplicate key
					return 'INSERT INTO settings (name, value) VALUES (\'rename_failed\', \'1\')';
				}

				throw new RuntimeException('The upgrade was interrupted');
			}

			return 'ALTER TABLE `' . $matches[1] . '` RENAME TO `' . $matches[2] . '`';
		}

		if (str_starts_with(trim($sql), 'CREATE TABLE IF NOT EXISTS `audit_log_time_repair`')) {
			return 'CREATE TABLE IF NOT EXISTS audit_log_time_repair (id INTEGER PRIMARY KEY, event_time TEXT NOT NULL)';
		}

		if (trim($sql) === 'SELECT @@session.time_zone') {
			return "SELECT 'SYSTEM'";
		}

		if (preg_match('/^SET FOREIGN_KEY_CHECKS = (\d)$/', trim($sql), $matches)) {
			return 'PRAGMA foreign_keys = ' . $matches[1];
		}

		return $sql;
	}
}

/**
 * @return list<string>
 */
function audit_probe_tables(PDO $conn): array {
	return $conn->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE '%audit%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Collectors in two zones, and events each written as the instant 08:00 UTC,
 * which the column reads back in the converting zone.
 */
function audit_probe_zone_events(PDO $conn): void {
	require_once CACTI_PATH_LIBRARY . '/audit.php';

	$conn->exec('CREATE TABLE poller (id INTEGER PRIMARY KEY, timezone TEXT)');
	$conn->exec("INSERT INTO poller VALUES (1, ''), (2, '+02:00')");
	$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, event_uuid TEXT, correlation_id TEXT, event_type TEXT, user_id TEXT,
		action TEXT, event_time TEXT, operation_outcome TEXT, target_type TEXT, target_id TEXT, details TEXT, integrity_hash TEXT)');

	// Each event stores the instant 08:00 UTC, which the column reads back in the converting zone
	$events = [
		1 => '2026-01-01 08:00:00',
		2 => '2026-01-01 10:00:00',
		3 => '2026-01-01 05:00:00',
	];

	foreach ($events as $id => $written) {
		$event = [
			'id'                => $id,
			'event_uuid'        => 'u' . $id,
			'correlation_id'    => '',
			'event_type'        => 'cacti.test',
			'user_id'           => '1',
			'action'            => 'save',
			'event_time'        => $written,
			'operation_outcome' => 'success',
			'target_type'       => '',
			'target_id'         => '',
			'details'           => '',
		];

		$insert = $conn->prepare('INSERT INTO audit_log VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
		$insert->execute([$id, $event['event_uuid'], '', 'cacti.test', '1', 'save', '2026-01-01 08:00:00', 'success', '', '', '', audit_event_integrity_hash($event)]);
	}
}

$conn = new Upgrade130AuditPDO();
// db_install_execute() reads its log settings
$conn->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');

$GLOBALS['database_sessions']["$database_hostname:$database_port:$database_default"] = $conn;

$scenario = $argv[1] ?? 'rename';
$verdict  = [];

ob_start();

switch ($scenario) {
	case 'rename':
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php'), (2, 'tree.php')");
		$conn->exec('CREATE TABLE plugin_audit_user_log_state (source_username TEXT, audit_id INTEGER)');

		upgrade_audit_rename_tables_1_3_0();

		// A second run finds nothing left to rename
		upgrade_audit_rename_tables_1_3_0();

		$verdict['tables'] = audit_probe_tables($conn);
		$verdict['pages']  = $conn->query('SELECT page FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		break;
	case 'replace_empty':
		$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");

		upgrade_audit_rename_tables_1_3_0();

		$verdict['tables'] = audit_probe_tables($conn);
		$verdict['pages']  = $conn->query('SELECT page FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		break;
	case 'keep_both':
		$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO audit_log VALUES (1, 'graphs.php')");
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");

		upgrade_audit_rename_tables_1_3_0();

		$verdict['tables'] = audit_probe_tables($conn);
		$verdict['pages']  = $conn->query('SELECT page FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
		$verdict['legacy'] = $conn->query('SELECT page FROM plugin_audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		break;
	case 'keep_family':
		$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO audit_log VALUES (1, 'graphs.php')");
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");
		$conn->exec('CREATE TABLE audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec('CREATE TABLE plugin_audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO plugin_audit_syslog_delivery VALUES (1, 'pending')");

		upgrade_audit_rename_tables_1_3_0();

		$verdict['tables']   = audit_probe_tables($conn);
		$verdict['delivery'] = $conn->query('SELECT COUNT(*) FROM audit_syslog_delivery')->fetchColumn();

		break;
	case 'orphans':
		$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");
		$conn->exec('CREATE TABLE audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO audit_syslog_delivery VALUES (1, 'pending')");
		$conn->exec('CREATE TABLE audit_user_log_state (source_username TEXT, audit_id INTEGER)');
		$conn->exec('CREATE TABLE plugin_audit_user_log_state (source_username TEXT, audit_id INTEGER)');
		$conn->exec("INSERT INTO audit_user_log_state VALUES ('stale', 1)");
		$conn->exec("INSERT INTO plugin_audit_user_log_state VALUES ('admin', 1)");

		upgrade_audit_rename_tables_1_3_0();

		$verdict['tables']   = audit_probe_tables($conn);
		$verdict['delivery'] = $conn->query('SELECT COUNT(*) FROM audit_syslog_delivery')->fetchColumn();
		$verdict['state']    = $conn->query('SELECT source_username FROM audit_user_log_state')->fetchAll(PDO::FETCH_COLUMN);

		break;
	case 'interrupted':
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");
		$conn->exec('CREATE TABLE plugin_audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO plugin_audit_syslog_delivery VALUES (1, 'pending')");

		// The upgrade stops after its first rename and is then run again
		Upgrade130AuditPDO::$renames_allowed = 1;

		try {
			upgrade_audit_rename_tables_1_3_0();
		} catch (RuntimeException) {
		}

		$verdict['first'] = audit_probe_tables($conn);

		Upgrade130AuditPDO::$renames_allowed = PHP_INT_MAX;
		upgrade_audit_rename_tables_1_3_0();

		$verdict['tables']   = audit_probe_tables($conn);
		$verdict['delivery'] = $conn->query('SELECT COUNT(*) FROM audit_syslog_delivery')->fetchColumn();

		break;
	case 'rename_error':
		$conn->exec("INSERT INTO settings VALUES ('rename_failed', '1')");
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");
		$conn->exec('CREATE TABLE plugin_audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO plugin_audit_syslog_delivery VALUES (1, 'pending')");

		// The event table rename fails, and the upgrade is then run again
		Upgrade130AuditPDO::$renames_allowed = 0;
		Upgrade130AuditPDO::$renames_error   = true;

		$verdict['renamed'] = upgrade_audit_rename_tables_1_3_0();
		$verdict['first']   = audit_probe_tables($conn);

		Upgrade130AuditPDO::$renames_allowed = PHP_INT_MAX;

		$verdict['retried']  = upgrade_audit_rename_tables_1_3_0();
		$verdict['tables']   = audit_probe_tables($conn);
		$verdict['delivery'] = $conn->query('SELECT COUNT(*) FROM audit_syslog_delivery')->fetchColumn();

		break;
	case 'count_error':
	case 'child_count_error':
		$parent = $scenario === 'count_error';

		$conn->exec('CREATE TABLE audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO audit_syslog_delivery VALUES (1, 'pending')");
		$conn->exec('CREATE TABLE plugin_audit_syslog_delivery (audit_id INTEGER, state TEXT)');

		if ($parent) {
			$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, page TEXT)');
			$conn->exec("INSERT INTO audit_log VALUES (1, 'graphs.php')");
			$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		}

		Upgrade130AuditPDO::$count_error = $parent ? 'audit_log' : 'audit_syslog_delivery';

		$verdict['renamed']  = upgrade_audit_rename_tables_1_3_0();
		$verdict['tables']   = audit_probe_tables($conn);
		$verdict['delivery'] = $conn->query('SELECT COUNT(*) FROM audit_syslog_delivery')->fetchColumn();

		break;
	case 'settings':
		$conn->exec("INSERT INTO settings VALUES
			('plugin_audit_enabled', 'on'),
			('plugin_audit_retention', '30'),
			('audit_retention', '365'),
			('audit_user_log_indexes_owned', 'plugin_audit_time,plugin_audit_result_time'),
			('audit_install_incomplete', 'on'),
			('audit_syslog_port', '514'),
			('pluginXauditXother', 'kept')");

		upgrade_audit_settings_1_3_0();
		upgrade_audit_settings_1_3_0();

		$verdict['settings'] = $conn->query("SELECT name, value FROM settings WHERE name != 'install_updated' ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);

		break;
	case 'drop_error':
		$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec("INSERT INTO plugin_audit_log VALUES (1, 'host.php')");
		$conn->exec('CREATE TABLE audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec('CREATE TABLE plugin_audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO plugin_audit_syslog_delivery VALUES (1, 'pending')");

		Upgrade130AuditPDO::$query_error = 'DROP TABLE';

		$verdict['renamed'] = upgrade_audit_rename_tables_1_3_0();
		$verdict['tables']  = audit_probe_tables($conn);

		break;
	case 'settings_error':
		$conn->exec("INSERT INTO settings VALUES ('plugin_audit_enabled', 'on')");

		Upgrade130AuditPDO::$query_error = 'WHERE name LIKE ?';

		upgrade_audit_settings_1_3_0();

		$verdict['settings'] = $conn->query("SELECT name, value FROM settings WHERE name LIKE '%audit%' ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR);

		break;
	case 'event_time_zones':
		audit_probe_zone_events($conn);

		// Audit 1.2 wrote PHP's local time and no event uuid
		date_default_timezone_set('Europe/Berlin');
		$conn->exec("INSERT INTO audit_log (id, event_uuid, event_time) VALUES (4, NULL, '2026-01-01 10:00:00')");

		$verdict['staged']  = upgrade_audit_event_time_repairs_1_3_0();
		$verdict['repairs'] = $conn->query('SELECT id, event_time FROM audit_log_time_repair ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

		break;
	case 'time_repairs':
		$conn->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, event_time TEXT)');
		$conn->exec("INSERT INTO audit_log VALUES (1, '2026-01-01 08:00:00'), (2, '2026-01-01 08:00:00')");

		upgrade_audit_stage_time_repairs_1_3_0([2 => '2026-01-01 10:00:00']);

		$verdict['staged'] = $conn->query('SELECT id, event_time FROM audit_log_time_repair')->fetchAll(PDO::FETCH_KEY_PAIR);

		// A column type that cannot be read restores nothing on a guess
		Upgrade130AuditPDO::$query_error = 'information_schema.COLUMNS';
		upgrade_audit_apply_time_repairs_1_3_0();
		Upgrade130AuditPDO::$query_error = '';
		$verdict['unconfirmed'] = $conn->query('SELECT event_time FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);

		// A restore that fails keeps the staged times for the next attempt
		Upgrade130AuditPDO::$query_error = 'SET event_time = (';
		upgrade_audit_restore_time_repairs_1_3_0();
		$verdict['kept'] = audit_probe_tables($conn);

		Upgrade130AuditPDO::$query_error = '';
		upgrade_audit_restore_time_repairs_1_3_0();

		$verdict['times']  = $conn->query('SELECT event_time FROM audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
		$verdict['tables'] = audit_probe_tables($conn);

		break;
	case 'realms_error':
		$conn->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
		$conn->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER, PRIMARY KEY (realm_id, user_id))');
		$conn->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER, PRIMARY KEY (group_id, realm_id))');
		$conn->exec("INSERT INTO plugin_realms VALUES (5, 'audit', 'audit.php', 'Audit Log User')");
		$conn->exec('INSERT INTO user_auth_realm VALUES (105, 3)');

		Upgrade130AuditPDO::$query_error = 'FROM plugin_realms';

		upgrade_audit_realms_1_3_0();

		$verdict['users']  = $conn->query('SELECT realm_id || ":" || user_id FROM user_auth_realm ORDER BY realm_id, user_id')->fetchAll(PDO::FETCH_COLUMN);
		$verdict['errors'] = 0;

		foreach ($GLOBALS['database_upgrade_status'] ?? [] as $entries) {
			foreach (is_array($entries) ? $entries : [] as $entry) {
				$verdict['errors'] += (is_array($entry) && ($entry['status'] ?? null) === DB_STATUS_ERROR) ? 1 : 0;
			}
		}

		break;
	case 'realms':
		$conn->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
		$conn->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER, PRIMARY KEY (realm_id, user_id))');
		$conn->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER, PRIMARY KEY (group_id, realm_id))');

		// Audit Log User is plugin realm 105, Audit Log Admin 106, and another plugin's realm 107
		$conn->exec("INSERT INTO plugin_realms VALUES
			(5, 'audit', 'audit.php', 'Audit Log User'),
			(6, 'audit', 'audit_manage.php', 'Audit Log Admin'),
			(7, 'thold', 'thold.php', 'Thresholds')");
		$conn->exec('INSERT INTO user_auth_realm VALUES (105, 3), (106, 4), (105, 4), (107, 5), (15, 6)');
		$conn->exec('INSERT INTO user_auth_group_realm VALUES (2, 105), (2, 106), (3, 107)');
		$conn->exec("INSERT INTO settings VALUES ('admin_user', '1')");

		upgrade_audit_realms_1_3_0();
		upgrade_audit_realms_1_3_0();

		$verdict['users']  = $conn->query('SELECT realm_id || ":" || user_id FROM user_auth_realm WHERE realm_id IN (30, 31, 32) ORDER BY realm_id, user_id')->fetchAll(PDO::FETCH_COLUMN);
		$verdict['groups'] = $conn->query('SELECT realm_id || ":" || group_id FROM user_auth_group_realm WHERE realm_id IN (30, 31, 32) ORDER BY realm_id, group_id')->fetchAll(PDO::FETCH_COLUMN);

		break;
	case 'realms_removed':
		$conn->exec('CREATE TABLE plugin_realms (id INTEGER PRIMARY KEY, plugin TEXT, file TEXT, display TEXT)');
		$conn->exec('CREATE TABLE user_auth_realm (realm_id INTEGER, user_id INTEGER, PRIMARY KEY (realm_id, user_id))');
		$conn->exec('CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER, PRIMARY KEY (group_id, realm_id))');
		// api_plugin_remove_realms() tells the collectors, and there are none
		$conn->exec('CREATE TABLE poller (id INTEGER PRIMARY KEY, last_status TEXT, disabled TEXT)');

		$conn->exec("INSERT INTO plugin_realms VALUES
			(5, 'audit', 'audit.php', 'Audit Log User'),
			(6, 'audit', 'audit_manage.php', 'Audit Log Admin'),
			(7, 'thold', 'thold.php', 'Thresholds')");
		$conn->exec('INSERT INTO user_auth_realm VALUES (105, 3), (106, 4), (105, 4), (107, 5), (15, 6)');
		$conn->exec('INSERT INTO user_auth_group_realm VALUES (2, 105), (2, 106), (3, 107)');
		$conn->exec("INSERT INTO settings VALUES ('admin_user', '1')");

		// A run that removed the plugin realms before the upgrade could read them
		api_plugin_remove_realms('audit');
		api_plugin_remove_realms('thold');

		$verdict['plugin'] = $conn->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id > 100')->fetchColumn()
			+ $conn->query('SELECT COUNT(*) FROM plugin_realms')->fetchColumn();

		upgrade_audit_realms_1_3_0();

		$verdict['users']  = $conn->query('SELECT realm_id || ":" || user_id FROM user_auth_realm WHERE realm_id IN (30, 31, 32) ORDER BY realm_id, user_id')->fetchAll(PDO::FETCH_COLUMN);
		$verdict['groups'] = $conn->query('SELECT realm_id || ":" || group_id FROM user_auth_group_realm WHERE realm_id IN (30, 31, 32) ORDER BY realm_id, group_id')->fetchAll(PDO::FETCH_COLUMN);

		break;
	case 'repair_errors':
		audit_probe_zone_events($conn);

		// A zone PHP does not know is left to the converting zone
		$conn->exec("INSERT INTO poller VALUES (3, 'SYSTEM')");

		// Each step that fails leaves the conversion for the next attempt
		foreach ([
			'zones'   => 'SELECT DISTINCT timezone',
			'events'  => 'integrity_hash IS NOT NULL',
			'create'  => 'CREATE TABLE IF NOT EXISTS `audit_log_time_repair`',
			'replace' => 'REPLACE INTO audit_log_time_repair',
		] as $step => $query) {
			Upgrade130AuditPDO::$query_error = $query;
			$verdict[$step] = upgrade_audit_event_time_repairs_1_3_0();
			$conn->exec('DROP TABLE IF EXISTS audit_log_time_repair');
		}

		// Audit 1.2 events, one with a time that can not be read
		date_default_timezone_set('Europe/Berlin');
		$conn->exec("INSERT INTO audit_log (id, event_uuid, event_time) VALUES (4, NULL, '2026-01-01 10:00:00'), (5, NULL, 'not a time')");

		Upgrade130AuditPDO::$query_error = 'event_uuid IS NULL';
		$verdict['local'] = upgrade_audit_stage_local_time_repairs_1_3_0();

		Upgrade130AuditPDO::$query_error = 'CREATE TABLE IF NOT EXISTS `audit_log_time_repair`';
		$verdict['local_stage'] = upgrade_audit_stage_local_time_repairs_1_3_0();

		Upgrade130AuditPDO::$query_error = '';
		$verdict['unreadable'] = upgrade_audit_stage_local_time_repairs_1_3_0();
		$verdict['staged']     = $conn->query('SELECT id, event_time FROM audit_log_time_repair ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
		$conn->exec('DROP TABLE audit_log_time_repair');

		// A column type or writer zone that can not be read converts nothing
		Upgrade130AuditPDO::$query_error = 'information_schema.COLUMNS';
		upgrade_audit_event_time_1_3_0();

		Upgrade130AuditPDO::$query_error = 'SELECT timezone';
		upgrade_audit_convert_event_time_1_3_0();

		Upgrade130AuditPDO::$query_error = '';
		$verdict['tables'] = audit_probe_tables($conn);

		break;
	case 'delete_error':
		$conn->exec('CREATE TABLE plugin_audit_log (id INTEGER PRIMARY KEY, page TEXT)');
		$conn->exec('CREATE TABLE audit_syslog_delivery (audit_id INTEGER, state TEXT)');
		$conn->exec("INSERT INTO audit_syslog_delivery VALUES (1, 'pending')");

		// Queue rows naming the events plugin_audit_log replaces can not be cleared
		Upgrade130AuditPDO::$query_error = 'DELETE FROM `audit_syslog_delivery`';

		$verdict['renamed']  = upgrade_audit_rename_tables_1_3_0();
		$verdict['tables']   = audit_probe_tables($conn);
		$verdict['delivery'] = $conn->query('SELECT COUNT(*) FROM audit_syslog_delivery')->fetchColumn();

		break;
}

ob_end_clean();

print json_encode($verdict);
