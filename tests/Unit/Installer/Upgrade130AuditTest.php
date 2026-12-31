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
 * The 1.3.0 upgrade adopts the Audit plugin's tables, settings and realms.
 * The renames and grants run for real against an in-memory database in a
 * child process, which runs as the installer without putting the rest of the
 * suite into installer mode.
 */

require_once dirname(__DIR__, 2) . '/Helpers/IsolatedProbe.php';

function upgrade_audit_probe(string $scenario) : array {
	return cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/Upgrade130AuditProbe.php', [$scenario], true);
}

/**
 * The column names of one CREATE TABLE statement, in order.
 *
 * @return list<string>
 */
function upgrade_audit_columns(string $sql, string $table) : array {
	$start = strpos($sql, '`' . $table . '` (');
	expect($start)->not->toBeFalse();

	$body = substr($sql, $start, strpos($sql, ') ENGINE=', $start) - $start);

	preg_match_all('/^\s*`(\w+)` /m', $body, $matches);

	return $matches[1];
}

test('a plugin_ prefixed Audit table is renamed with its rows', function () {
	$verdict = upgrade_audit_probe('rename');

	expect($verdict['tables'])->toBe(['audit_log', 'audit_user_log_state'])
		->and($verdict['pages'])->toBe(['host.php', 'tree.php']);
});

test('a prefixed Audit table replaces an empty table of the new name', function () {
	$verdict = upgrade_audit_probe('replace_empty');

	expect($verdict['tables'])->toBe(['audit_log'])
		->and($verdict['pages'])->toBe(['host.php']);
});

test('when both Audit tables hold rows, neither is dropped', function () {
	$verdict = upgrade_audit_probe('keep_both');

	expect($verdict['tables'])->toBe(['audit_log', 'plugin_audit_log'])
		->and($verdict['pages'])->toBe(['graphs.php'])
		->and($verdict['legacy'])->toBe(['host.php']);
});

test('a prefixed Syslog queue stays with its prefixed event table when audit_log already holds events', function () {
	$verdict = upgrade_audit_probe('keep_family');

	expect($verdict['tables'])->toBe(['audit_log', 'audit_syslog_delivery', 'plugin_audit_log', 'plugin_audit_syslog_delivery'])
		->and((int) $verdict['delivery'])->toBe(0);
});

test('adopting the prefixed event table clears queue rows that named events of the replaced table', function () {
	$verdict = upgrade_audit_probe('orphans');

	expect($verdict['tables'])->toBe(['audit_log', 'audit_syslog_delivery', 'audit_user_log_state'])
		->and((int) $verdict['delivery'])->toBe(0)
		->and($verdict['state'])->toBe(['admin']);
});

test('an upgrade interrupted between the Audit renames keeps the queue when it runs again', function () {
	$verdict = upgrade_audit_probe('interrupted');

	expect($verdict['first'])->toBe(['audit_log', 'plugin_audit_syslog_delivery'])
		->and($verdict['tables'])->toBe(['audit_log', 'audit_syslog_delivery'])
		->and((int) $verdict['delivery'])->toBe(1);
});

test('a failed Audit event table rename stops the rename before any queue moves', function () {
	$verdict = upgrade_audit_probe('rename_error');

	expect($verdict['renamed'])->toBeFalse()
		->and($verdict['first'])->toBe(['plugin_audit_log', 'plugin_audit_syslog_delivery'])
		->and($verdict['retried'])->toBeTrue()
		->and($verdict['tables'])->toBe(['audit_log', 'audit_syslog_delivery'])
		->and((int) $verdict['delivery'])->toBe(1);
});

test('a row count that fails stops the rename before any Audit table is dropped or emptied', function (string $scenario, array $tables) {
	$verdict = upgrade_audit_probe($scenario);

	expect($verdict['renamed'])->toBeFalse()
		->and($verdict['tables'])->toBe($tables)
		->and((int) $verdict['delivery'])->toBe(1);
})->with([
	'event table'  => ['count_error', ['audit_log', 'audit_syslog_delivery', 'plugin_audit_log', 'plugin_audit_syslog_delivery']],
	'queue table'  => ['child_count_error', ['audit_syslog_delivery', 'plugin_audit_syslog_delivery']],
]);

test('a table that cannot be dropped stops the adoption before anything is renamed', function () {
	$verdict = upgrade_audit_probe('drop_error');

	expect($verdict['renamed'])->toBeFalse()
		->and($verdict['tables'])->toBe(['audit_log', 'audit_syslog_delivery', 'plugin_audit_log', 'plugin_audit_syslog_delivery']);
});

test('a failed plugin settings lookup leaves the plugin settings for the next attempt', function () {
	expect(upgrade_audit_probe('settings_error')['settings'])->toBe(['plugin_audit_enabled' => 'on']);
});

test('a failed plugin realm lookup is an upgrade error and grants nothing', function () {
	$verdict = upgrade_audit_probe('realms_error');

	// The installer keeps the plugin realms while the upgrade reports an error
	expect($verdict['users'])->toBe(['105:3'])
		->and($verdict['errors'])->toBeGreaterThan(0);
});

test('Audit 1.2 CLI runs get the type and target core recognises a CLI run by', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/1_3_0.php');

	expect($source)->toContain("SET event_type = 'cacti.cli.executed',\n\t\t\tevent_category = 'system',\n\t\t\tactor_type = 'system',\n\t\t\ttarget_type = 'cli_command',")
		->toContain("WHERE event_uuid IS NULL\n\t\tAND action = 'cli'\n\t\tAND user_id = 0\n\t\tAND event_type = 'cacti.request'\");")
		->and(strpos($source, "SET event_type = 'cacti.cli.executed'"))->toBeLessThan(strpos($source, "\n\t" . 'upgrade_audit_event_time_1_3_0($poller_id, $php_zone);'));
});

test('the plugin outcome column is dropped only after its values were copied', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/1_3_0.php');

	expect($source)->toContain("\$copied = db_install_execute(\"UPDATE audit_log\n\t\t\t\tSET request_status = outcome")
		->toContain("if (\$copied === DB_STATUS_SUCCESS) {\n\t\t\t\tdb_install_drop_column('audit_log', 'outcome');");
});

test('an event another collector wrote in its own zone keeps the time its hash verifies', function () {
	$verdict = upgrade_audit_probe('event_time_zones');

	// Event 1 verifies as converted, event 2 only in the +02:00 collector's zone, event 3 in none,
	// and Audit 1.2's event 4 moves from Berlin local time to UTC
	expect($verdict['staged'])->toBeTrue()
		->and($verdict['repairs'])->toBe(['2' => '2026-01-01 10:00:00', '4' => '2026-01-01 09:00:00']);
});

test('event times staged before the conversion are restored after it, and kept until that works', function () {
	$verdict = upgrade_audit_probe('time_repairs');

	expect($verdict['staged'])->toBe(['2' => '2026-01-01 10:00:00'])
		->and($verdict['unconfirmed'])->toBe(['2026-01-01 08:00:00', '2026-01-01 08:00:00'])
		->and($verdict['kept'])->toBe(['audit_log', 'audit_log_time_repair'])
		->and($verdict['times'])->toBe(['2026-01-01 08:00:00', '2026-01-01 10:00:00'])
		->and($verdict['tables'])->toBe(['audit_log']);
});

test('the Audit event time is converted in the zone the plugin wrote it in', function () {
	$source = file_get_contents(dirname(__DIR__, 3) . '/install/upgrades/1_3_0.php');
	$start  = strpos($source, 'function upgrade_audit_convert_event_time_1_3_0(');
	$body   = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	// lib/database.php sets every connection of a collector to its poller's time zone
	expect($body)->toContain("\$lookup = db_install_fetch_cell('SELECT timezone\n\t\t\tFROM poller\n\t\t\tWHERE id = ?'")
		->toContain("if (\$lookup['status'] !== DB_STATUS_SUCCESS) {")
		->toContain("db_install_execute('SET SESSION time_zone = ?', [\$writer])")
		->toContain('if ($zoned === DB_STATUS_SUCCESS && upgrade_audit_event_time_repairs_1_3_0($local)) {')
		->and(strpos($body, "if (\$lookup['status'] !== DB_STATUS_SUCCESS) {"))->toBeLessThan(strpos($body, 'ALTER TABLE audit_log MODIFY event_time'));
});

test('plugin_audit settings lose the prefix, an existing audit setting is kept, and plugin-only settings go', function () {
	expect(upgrade_audit_probe('settings')['settings'])->toBe([
		'audit_enabled'      => 'on',
		'audit_retention'    => '365',
		'audit_syslog_port'  => '514',
		'pluginXauditXother' => 'kept',
	]);
});

test('holders of the plugin realms and the primary administrator receive the core Audit realms', function () {
	$verdict = upgrade_audit_probe('realms');

	expect($verdict['users'])->toBe(['31:1', '31:3', '31:4', '32:1', '32:4'])
		->and($verdict['groups'])->toBe(['31:2', '32:2']);
});

test('holders of plugin realms removed before the upgrade still receive the core Audit realms', function () {
	// cli/install_cacti.php --install could forget the plugin realms on a release it did not upgrade (#9783)
	$verdict = upgrade_audit_probe('realms_removed');

	expect($verdict['plugin'])->toBe(0)
		->and($verdict['users'])->toBe(['31:1', '31:3', '31:4', '32:1', '32:4'])
		->and($verdict['groups'])->toBe(['31:2', '32:2']);
});

test('asking for the Audit schema before the upgrade creates it does not hide the new table from the upgrade', function () {
	// install_cacti.php loads include/global.php, which asks, and only then upgrades
	$verdict = cacti_test_isolated_probe(dirname(__DIR__, 2) . '/fixtures/Installer/AuditSchemaCacheProbe.php');

	expect($verdict)->toBe(['before' => false, 'core' => true, 'after' => true]);
});

test('the Audit adoption runs during the 1.3.0 upgrade', function () {
	$source = file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php');

	$start = strpos($source, 'function upgrade_to_1_3_0(');
	$body  = substr($source, $start, strpos($source, "\n}\n", $start) - $start);

	// After user_log is rebuilt with its id key, so the Audit indexes land on the new table
	expect($body)->toContain("\tupgrade_audit_1_3_0();\n")
		->and(strpos($body, 'upgrade_audit_1_3_0();'))->toBeGreaterThan(strpos($body, 'upgrade_rrdcheck_user_log_keys();'));
});

test('a fresh install and an upgrade create the same Audit tables', function () {
	$fresh   = file_get_contents(CACTI_PATH_BASE . '/cacti.sql');
	$upgrade = file_get_contents(CACTI_PATH_BASE . '/install/upgrades/1_3_0.php');

	foreach (['audit_log', 'audit_syslog_delivery', 'audit_user_log_state'] as $table) {
		expect(upgrade_audit_columns($upgrade, $table))->toBe(upgrade_audit_columns($fresh, $table));
	}

	$user_log = substr($fresh, strpos($fresh, 'CREATE TABLE `user_log` ('));
	$user_log = substr($user_log, 0, strpos($user_log, ') ENGINE='));

	expect($user_log)->toContain('KEY `audit_time` (`time`,`username`,`user_id`)')
		->toContain('KEY `audit_result_time` (`result`,`time`)')
		->and($upgrade)->toContain("db_install_add_key('user_log', 'INDEX', 'audit_time', ['time', 'username', 'user_id']);")
		->toContain("db_install_add_key('user_log', 'INDEX', 'audit_result_time', ['result', 'time']);");

	expect($fresh)->toContain("INSERT INTO user_auth_realm VALUES (31,1);\n")
		->toContain("INSERT INTO user_auth_realm VALUES (32,1);\n");
});

test('an event time conversion that can not read or stage what it needs waits for the next attempt', function () {
	$verdict = upgrade_audit_probe('repair_errors');

	expect($verdict['zones'])->toBeFalse()
		->and($verdict['events'])->toBeFalse()
		->and($verdict['create'])->toBeFalse()
		->and($verdict['replace'])->toBeFalse()
		->and($verdict['local'])->toBeFalse()
		->and($verdict['local_stage'])->toBeFalse()
		// an Audit 1.2 time that can not be read is left as it is
		->and($verdict['unreadable'])->toBeTrue()
		->and($verdict['staged'])->toBe(['4' => '2026-01-01 09:00:00'])
		->and($verdict['tables'])->toBe(['audit_log']);
});

test('queue rows of the replaced event table that can not be cleared stop the rename', function () {
	$verdict = upgrade_audit_probe('delete_error');

	expect($verdict['renamed'])->toBeFalse()
		->and($verdict['tables'])->toBe(['audit_syslog_delivery', 'plugin_audit_log'])
		->and((int) $verdict['delivery'])->toBe(1);
});
