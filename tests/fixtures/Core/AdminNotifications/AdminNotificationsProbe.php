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

/*
 * Exercises the Administrative Notification Patterns, debounce, plugin API
 * and the 1.3.0 settings migration against the database of
 * include/config.php.  It drops and recreates the admin_notifications
 * tables, so only run it on a scratch database.
 */
$root = dirname(__DIR__, 4);
chdir($root);
include($root . '/include/cli_check.php');
include_once($root . '/install/functions.php');
include_once($root . '/install/upgrades/1_3_0.php');
include_once(__DIR__ . '/plugins/fakeplug/raise.php');

$fail = 0;

function ok($condition, $label) {
	global $fail;

	print ($condition ? 'PASS ' : 'FAIL ') . $label . PHP_EOL;

	if (!$condition) {
		$fail++;
	}
}

function pattern_row($pattern) {
	list($text, $match_type) = admin_notification_parse_pattern($pattern);

	return db_fetch_row_prepared('SELECT *
		FROM admin_notifications
		WHERE pattern = ?
		AND match_type = ?',
		array($text, $match_type));
}

function create_tables($root) {
	db_execute('DROP TABLE IF EXISTS admin_notifications, admin_notifications_state');

	preg_match_all('/^CREATE TABLE `admin_notifications(_state)?`.*?;$/ms', file_get_contents($root . '/cacti.sql'), $matches);

	foreach ($matches[0] as $sql) {
		db_execute(rtrim($sql, ';'));
	}

	admin_notifications_available(true);
}

define('IN_CACTI_INSTALL', 1);

create_tables($root);
db_execute('DELETE FROM settings WHERE name LIKE "debounce\_%"');

admin_notification_register_known();
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications WHERE source = "core"') == cacti_sizeof(admin_notification_known()), 'every known core pattern is registered');
$r = pattern_row('poller_output_not_empty:*');
ok(cacti_sizeof($r) && $r['match_type'] == 'prefix' && $r['name'] == 'Data Collector Poller Output Table Not Empty' && $r['frequency'] == 3600, 'Poller Output Not Empty is listed as a Begins With pattern');

/* a prefix pattern debounces each id separately */
ok(debounce_run_notification('poller_heartbeat_3', 1800) === true, 'prefix: first id sends');
ok(debounce_run_notification('poller_heartbeat_3', 1800) === false, 'prefix: same id is suppressed');
ok(debounce_run_notification('poller_heartbeat_4', 1800) === true, 'prefix: another id sends');
$r = pattern_row('poller_heartbeat_*');
ok($r['total_logged'] == 3 && $r['total_sent'] == 2 && $r['last_sent'] > 0, 'prefix: totals are kept on the pattern');
ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE notification_id = ?', array($r['id'])) == 2, 'prefix: one state row per id');
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications') == cacti_sizeof(admin_notification_known()), 'known ids register no extra rows');

/* the interval and status set on the pattern win over the caller */
db_execute_prepared('UPDATE admin_notifications SET frequency = 0 WHERE id = ?', array($r['id']));
ok(debounce_run_notification('poller_heartbeat_3', 1800) === true, 'interval changed to Never sends');
db_execute_prepared('UPDATE admin_notifications SET frequency = 600 WHERE id = ?', array($r['id']));
db_execute_prepared('UPDATE admin_notifications_state SET last_sent = ? WHERE hash = ?', array(time() - 601, md5('poller_heartbeat_3')));
ok(debounce_run_notification('poller_heartbeat_3', 1800) === true, 'an expired window sends');
ok(debounce_run_notification('poller_heartbeat_3', 1800) === false, 'a current window suppresses');
db_execute_prepared('UPDATE admin_notifications SET enabled = "" WHERE id = ?', array($r['id']));
ok(debounce_run_notification('poller_heartbeat_9', 0) === false, 'a disabled pattern suppresses every id');
ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE notification_id = ?', array($r['id'])) == 3, 'a disabled pattern still records each new id');
ok(db_fetch_cell_prepared('SELECT instance FROM admin_notifications_state WHERE hash = ?', array(md5('poller_heartbeat_9'))) == 'poller_heartbeat_9', 'each instance keeps its id');

/* never debounce */
ok(debounce_run_notification('cactid_started', 0) === true && debounce_run_notification('cactid_started', 0) === true, 'Never sends every occurrence');

/* plugin discovery and registration */
ok(fakeplug_raise('thold_breach:42', 3600) === true, 'plugin id is discovered and sent');
$r = pattern_row('thold_breach:42');
ok(cacti_sizeof($r) && $r['source'] == 'fakeplug' && $r['match_type'] == 'exact' && $r['name'] == 'Discovered Debounce' && $r['frequency'] == 3600, 'discovered id is an exact pattern from its plugin');
ok(api_plugin_register_notification('fakeplug', 'thold_breach:*', 'Threshold Breached', 7200), 'plugin registers a Begins With pattern');
ok(admin_notification_find('thold_breach:42')['id'] == $r['id'], 'an exact pattern is preferred over a prefix');
ok(admin_notification_find('thold_breach:43')['id'] == pattern_row('thold_breach:*')['id'], 'other ids match the prefix');
ok(api_plugin_register_notification('fakeplug', 'thold_breach:42', 'Breach 42', 600) && pattern_row('thold_breach:42')['name'] == 'Breach 42', 'registration replaces a discovered name');
db_execute_prepared('UPDATE admin_notifications SET name = "Mine", frequency = 1200, custom = "on" WHERE id = ?', array($r['id']));
api_plugin_register_notification('fakeplug', 'thold_breach:42', 'Breach 42', 600);
$r = pattern_row('thold_breach:42');
ok($r['name'] == 'Mine' && $r['frequency'] == 1200, 'registration keeps administrator changes');
ok(api_plugin_register_notification('core', 'x', 'y') === false, 'a plugin can not register as core');

api_plugin_unregister_notification('fakeplug', 'thold_breach:42');
ok(!cacti_sizeof(pattern_row('thold_breach:42')) && cacti_sizeof(pattern_row('thold_breach:*')), 'unregister removes one pattern');
ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE hash = ?', array(md5('thold_breach:42'))) == 0, 'unregister removes its state');
api_plugin_unregister_notification('core');
ok(cacti_sizeof(pattern_row('cactid_started')), 'core patterns can not be unregistered');
api_plugin_register_notification('fakeplug', 'fakeplug_u', 'U');
api_plugin_uninstall('fakeplug');
ok(!cacti_sizeof(pattern_row('fakeplug_u')) && !cacti_sizeof(pattern_row('thold_breach:*')), 'uninstall removes the plugin patterns');

/* the settings based debounce is used before the upgrade */
db_execute('DROP TABLE admin_notifications, admin_notifications_state');
admin_notifications_available(true);
ok(debounce_run_notification('legacy_path', 7200) === true, 'legacy fallback sends');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name = "debounce_' . md5('legacy_path') . '"') == 1, 'legacy fallback stores state in settings');

/* upgrade migration */
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?), (?, ?), (?, ?)', array(
	'debounce_' . md5('poller_down:2'), json_encode(array('id' => 'poller_down:2', 'timestamp' => 1000, 'frequency' => 7200)),
	'debounce_db_offline', '2000',
	'debounce_poller_down:2', '3000',
	'debounce_' . md5('lost'), '4000',
));
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?), (?, ?)', array(
	'poller_output_debounce', '600',
	'poller_runtime_exceeded', '1200',
	'debounce_' . md5('poller_output_not_empty'), json_encode(array('id' => 'poller_output_not_empty', 'timestamp' => 5000, 'frequency' => 600)),
));
upgrade_admin_notifications_1_3_0();
ok(admin_notifications_available(true), 'upgrade creates the tables');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name LIKE "debounce\_%"') == 0, 'upgrade deletes the debounce settings');
$r = pattern_row('poller_down:*');
ok($r['last_sent'] == 3000 && $r['total_sent'] == 1, 'migrated ids keep their newest send on the pattern');
ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', array(md5('poller_down:2'))) == 3000, 'migrated id keeps its own window');
$r = pattern_row('legacy_path');
ok(cacti_sizeof($r) && $r['source'] == 'unknown' && $r['name'] == 'Discovered Debounce', 'an unknown id becomes an exact pattern');
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications') == cacti_sizeof(admin_notification_known()) + 1, 'an id that can not be recovered is skipped');
ok(debounce_run_notification('db_offline', 7200) === true, 'a migrated window that has expired sends');
ok(pattern_row('poller_output_not_empty:*')['frequency'] == 600 && pattern_row('poller_cycle_exceeded:*')['frequency'] == 1200, 'the former interval settings become the pattern intervals');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name IN ("poller_output_debounce", "poller_runtime_exceeded")') == 0, 'the former interval settings are deleted');
ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', array(md5('poller_output_not_empty:1'))) == 5000, 'the former shared id moves to the main Data Collector id');

print ($fail ? "$fail FAILURES" : 'ALL PASSED') . PHP_EOL;

exit($fail ? 1 : 0);