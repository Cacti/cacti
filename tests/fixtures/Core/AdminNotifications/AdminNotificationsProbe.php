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
	[$text, $match_type] = admin_notification_parse_pattern($pattern);

	return db_fetch_row_prepared('SELECT *
		FROM admin_notifications
		WHERE pattern = ?
		AND match_type = ?',
		[$text, $match_type]);
}

// runs as the given Data Collector, with the given connection mode and main database connection
function as_collector($poller_id, $connection, $main) {
	$GLOBALS['config']['poller_id']  = $poller_id;
	$GLOBALS['config']['connection'] = $connection;
	$GLOBALS['remote_db_cnn_id']     = $main;
}

function create_tables($root) {
	db_execute('DROP TABLE IF EXISTS admin_notifications, admin_notifications_state, admin_notifications_receipts');

	preg_match_all('/^CREATE TABLE `admin_notifications(_state|_receipts)?`.*?;$/ms', file_get_contents($root . '/cacti.sql'), $matches);

	foreach ($matches[0] as $sql) {
		db_execute(rtrim($sql, ';'));
	}

	admin_notifications_available(true);
}

create_tables($root);
db_execute('DELETE FROM settings WHERE name LIKE "debounce\_%"');

admin_notification_register_known();
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications WHERE source = "core"') == cacti_sizeof(admin_notification_known()), 'every known core pattern is registered');
$r = pattern_row('poller_output_not_empty:*');
ok(cacti_sizeof($r) && $r['match_type'] == 'prefix' && $r['name'] == 'Data Collector Poller Output Table Not Empty' && $r['frequency'] == 3600, 'Poller Output Not Empty is listed as a Begins With pattern');

// a prefix pattern debounces each id separately
ok(debounce_run_notification('poller_heartbeat_3', 1800) === true, 'prefix: first id sends');
ok(debounce_run_notification('poller_heartbeat_3', 1800) === false, 'prefix: same id is suppressed');
ok(debounce_run_notification('poller_heartbeat_4', 1800) === true, 'prefix: another id sends');
$r = pattern_row('poller_heartbeat_*');
ok($r['total_logged'] == 3 && $r['total_sent'] == 2 && $r['last_sent'] > 0, 'prefix: totals are kept on the pattern');
ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE notification_id = ?', [$r['id']]) == 2, 'prefix: one state row per id');
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications') == cacti_sizeof(admin_notification_known()), 'known ids register no extra rows');

// the interval and status set on the pattern win over the caller
db_execute_prepared('UPDATE admin_notifications SET frequency = 0 WHERE id = ?', [$r['id']]);
ok(debounce_run_notification('poller_heartbeat_3', 1800) === true, 'interval changed to Never sends');
db_execute_prepared('UPDATE admin_notifications SET frequency = 600 WHERE id = ?', [$r['id']]);
db_execute_prepared('UPDATE admin_notifications_state SET last_sent = ? WHERE hash = ?', [time() - 601, admin_notification_hash('poller_heartbeat_3')]);
ok(debounce_run_notification('poller_heartbeat_3', 1800) === true, 'an expired window sends');
ok(debounce_run_notification('poller_heartbeat_3', 1800) === false, 'a current window suppresses');
db_execute_prepared('UPDATE admin_notifications SET enabled = "" WHERE id = ?', [$r['id']]);
ok(debounce_run_notification('poller_heartbeat_9', 0) === false, 'a disabled pattern suppresses every id');
ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE notification_id = ?', [$r['id']]) == 3, 'a disabled pattern still records each new id');
ok(db_fetch_cell_prepared('SELECT instance FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_heartbeat_9')]) == 'poller_heartbeat_9', 'each instance keeps its id');

// never debounce
ok(debounce_run_notification('cactid_started:1', 0) === true, 'Never sends the first occurrence');
ok(debounce_run_notification('cactid_started:1', 0) === true, 'Never sends every later occurrence');
ok(debounce_run_notification('cactid_started:2', 0) === true && db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE notification_id = ?', [pattern_row('cactid_started:*')['id']]) == 2, 'each Data Collector daemon is its own instance');

// plugin discovery and registration
ok(fakeplug_raise('thold_breach:42', 3600) === true, 'plugin id is discovered and sent');
$r = pattern_row('thold_breach:42');
ok(cacti_sizeof($r) && $r['source'] == 'fakeplug' && $r['match_type'] == 'exact' && $r['name'] == 'Discovered Debounce' && $r['frequency'] == 3600, 'discovered id is an exact pattern from its plugin');
ok(api_plugin_register_notification('fakeplug', 'thold_breach:*', 'Threshold Breached', 7200), 'plugin registers a Begins With pattern');
ok(admin_notification_find('thold_breach:42')['id'] == $r['id'], 'an exact pattern is preferred over a prefix');
ok(admin_notification_find('thold_breach:43')['id'] == pattern_row('thold_breach:*')['id'], 'other ids match the prefix');
ok(api_plugin_register_notification('fakeplug', 'thold_breach:42', 'Breach 42', 600) && pattern_row('thold_breach:42')['name'] == 'Breach 42', 'registration replaces a discovered name');
db_execute_prepared('UPDATE admin_notifications SET name = "Mine", frequency = 1200, custom = "on" WHERE id = ?', [$r['id']]);
api_plugin_register_notification('fakeplug', 'thold_breach:42', 'Breach 42', 600);
$r = pattern_row('thold_breach:42');
ok($r['name'] == 'Mine' && $r['frequency'] == 1200, 'registration keeps administrator changes');
ok(api_plugin_register_notification('core', 'x', 'y') === false, 'a plugin can not register as core');

api_plugin_unregister_notification('fakeplug', 'thold_breach:42');
ok(!cacti_sizeof(pattern_row('thold_breach:42')) && cacti_sizeof(pattern_row('thold_breach:*')), 'unregister removes one pattern');
ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('thold_breach:42')]) == 0, 'unregister removes its state');
api_plugin_unregister_notification('core');
api_plugin_unregister_notification('CORE');
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications WHERE source = "core"') > 0, 'a source in another case does not unregister core');
ok(cacti_sizeof(pattern_row('cactid_started:*')), 'core patterns can not be unregistered');
api_plugin_register_notification('fakeplug', 'fakeplug_u', 'U');
api_plugin_uninstall('fakeplug');
ok(!cacti_sizeof(pattern_row('fakeplug_u')) && !cacti_sizeof(pattern_row('thold_breach:*')), 'uninstall removes the plugin patterns');

// patterns Cacti raises are reserved, even before they are registered
db_execute('DELETE FROM admin_notifications WHERE pattern = "db_offline"');
ok(api_plugin_register_notification('otherplug', 'db_offline', 'Mine', 60) === false && !cacti_sizeof(pattern_row('db_offline')), 'a plugin can not register a core pattern that is not registered yet');
ok(api_plugin_register_notification('otherplug', 'poller_down:5', 'Mine', 60) === false, 'a plugin can not register an id a core pattern covers');
ok(api_plugin_register_notification('otherplug', 'db_*', 'Mine', 60, false) === false && !cacti_sizeof(pattern_row('db_*')), 'a plugin can not register a prefix that covers a core pattern');
ok(api_plugin_register_notification('otherplug', 'DB_OFFLINE', 'Mine', 60, false) === false, 'a plugin can not register a core pattern in another case');
ok(api_plugin_register_notification('otherplug', 'DB_*', 'Mine', 60, false) === false, 'a plugin can not register a covering prefix in another case');
ok(api_plugin_register_notification('otherplug', 'POLLER_DOWN:2*', 'Mine', 60, false) === false, 'a plugin can not register a prefix inside a core pattern in another case');
admin_notification_register_known();

// a registration never takes over a pattern core or another plugin owns
ok(api_plugin_register_notification('otherplug', 'db_offline', 'Mine Now', 60) === false, 'a plugin can not take over a core pattern');
$r = pattern_row('db_offline');
ok($r['source'] == 'core' && $r['frequency'] == 7200 && admin_notification_is_fixed($r), 'the core pattern keeps its owner and interval');
api_plugin_register_notification('firstplug', 'shared_id', 'First', 60);
ok(api_plugin_register_notification('secondplug', 'shared_id', 'Second', 120) === false && pattern_row('shared_id')['source'] == 'firstplug', 'a plugin can not take over another plugin pattern');
api_plugin_unregister_notification('secondplug');
ok(cacti_sizeof(pattern_row('shared_id')), 'uninstalling the other plugin leaves the pattern');
api_plugin_unregister_notification('firstplug');

// an id raised by core that no pattern knows is discovered, editable and deletable
ok(debounce_run_notification('core_unknown_id', 600) === true, 'a core id no pattern knows sends');
$r = pattern_row('core_unknown_id');
ok($r['source'] == 'core' && $r['discovered'] == 'on' && !admin_notification_is_fixed($r), 'a core-origin discovery is not fixed');
ok(api_plugin_register_notification('claimplug', 'core_unknown_id', 'Claimed', 900) && pattern_row('core_unknown_id')['source'] == 'claimplug' && pattern_row('core_unknown_id')['discovered'] == '', 'a plugin claims an unchanged discovery');
api_plugin_unregister_notification('claimplug');

// LDAP is debounced hourly by its pattern, not a separate timer
ok(pattern_row('ldap_search_account')['frequency'] == 3600, 'LDAP Search Account defaults to one hour');
ok(debounce_run_notification('ldap_search_account', 3600) === true, 'LDAP Search Account sends');
ok(debounce_run_notification('ldap_search_account', 3600) === false, 'LDAP Search Account sends once an hour');
db_execute('UPDATE admin_notifications_state SET last_sent = 0');
ok(debounce_run_notification('ldap_search_account', 3600) === true, 'a Reset LDAP Search Account sends again');
ok(pattern_row('ldap_directory_error')['frequency'] == 3600, 'LDAP Directory Error defaults to one hour');
ok(debounce_run_notification('ldap_directory_error', 3600) === true, 'LDAP Directory Error sends');
ok(debounce_run_notification('ldap_directory_error', 3600) === false, 'LDAP Directory Error sends once an hour');

// a remote Data Collector that is online uses the main database, one that is offline its own
$saved_poller     = $config['poller_id'];
$saved_connection = $config['connection'];
$main             = db_connect_real($database_hostname, $database_username, $database_password, $database_default, $database_type, $database_port);
as_collector(2, 'online', $main);
ok(is_object($main) && admin_notification_db() === $main, 'an online remote Data Collector uses the main database');
ok(debounce_run_notification('poller_down:77', 7200) === true && db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_down:77')], '', true, $main) == 1, 'its notifications are recorded in the main database');
as_collector(2, 'offline', $main);
ok(admin_notification_db() === false, 'an offline remote Data Collector uses its own database');
as_collector($saved_poller, $saved_connection, false);

// a Remote Data Collector receives the settings it uses while offline, and keeps its own debounce state
if (getenv('CACTI_ADMIN_NOTIFICATIONS_REMOTE_DB')) {
	include_once($root . '/lib/poller.php');

	$remote = db_connect_real($database_hostname, $database_username, $database_password, getenv('CACTI_ADMIN_NOTIFICATIONS_REMOTE_DB'), $database_type, $database_port);

	db_execute('DROP TABLE IF EXISTS admin_notifications, admin_notifications_state', true, $remote);
	db_execute('UPDATE admin_notifications SET enabled = "", custom = "on" WHERE pattern = "db_offline"');
	db_execute('UPDATE admin_notifications SET frequency = 600, custom = "on" WHERE pattern = "missing:"');

	replicate_out_admin_notifications($remote, 2);

	$remote_db = db_fetch_assoc('SELECT pattern, match_type, enabled, frequency FROM admin_notifications ORDER BY id', true, $remote);
	ok(is_array($remote_db) && $remote_db == db_fetch_assoc('SELECT pattern, match_type, enabled, frequency FROM admin_notifications ORDER BY id'), 'the remote Data Collector receives every pattern with its status and interval');
	ok((bool) db_fetch_cell("SHOW TABLES LIKE 'admin_notifications_state'", '', false, $remote), 'the remote Data Collector gets a debounce state table');

	db_execute_prepared('INSERT INTO admin_notifications_state (hash, notification_id, instance, last_sent) VALUES (?, 1, ?, 12345)', [admin_notification_hash('remote_only'), 'remote_only'], true, $remote);
	db_execute_prepared('INSERT INTO admin_notifications_state (hash, notification_id, instance, last_sent) VALUES (?, 999999, ?, 54321)', [admin_notification_hash('poller_down:9'), 'poller_down:9'], true, $remote);
	replicate_out_admin_notifications($remote, 2);
	ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('remote_only')], '', true, $remote) == 12345, 'a sync keeps the remote debounce state');
	ok(db_fetch_cell_prepared('SELECT notification_id FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_down:9')], '', true, $remote) == pattern_row('poller_down:*')['id'], 'a sync points each remote instance at its copied pattern');

	// a state table from before the pending counts gets them at the next sync
	db_execute('ALTER TABLE admin_notifications_state DROP COLUMN recovery_sent, DROP COLUMN recovery_logged, DROP COLUMN recovery_generation, DROP COLUMN pending_sent, DROP COLUMN pending_logged', true, $remote);
	replicate_out_admin_notifications($remote, 2);
	ok(db_fetch_cell("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_notifications_state' AND COLUMN_NAME IN ('pending_logged', 'pending_sent', 'recovery_generation', 'recovery_logged', 'recovery_sent')", '', true, $remote) == 5, 'a sync adds the recovery columns to an older remote state table');

	// the remote database plays the main Cacti server, which keeps the receipts of the batches it was sent
	preg_match('/^CREATE TABLE `admin_notifications_receipts`.*?;$/ms', (string) file_get_contents($root . '/cacti.sql'), $receipts);
	db_execute('DROP TABLE IF EXISTS admin_notifications_receipts', true, $remote);
	db_execute(rtrim($receipts[0], ';'), true, $remote);

	// the default database is the offline Data Collector's own, and the remote database plays the main Cacti server
	$main_totals = 'SELECT total_logged, total_sent FROM admin_notifications WHERE pattern = "poller_down:" AND match_type = "prefix"';
	$before      = db_fetch_row($main_totals, true, $remote);

	as_collector(2, 'offline', $main);
	ok(debounce_run_notification('poller_down:88', 7200) === true && debounce_run_notification('poller_down:88', 7200) === false, 'an offline remote Data Collector debounces on its own');
	ok(debounce_run_notification('offline_discovery', 600) === true, 'an offline remote Data Collector discovers a notification');
	$pending = db_fetch_row_prepared('SELECT pending_logged, pending_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_down:88')]);
	ok($pending['pending_logged'] == 2 && $pending['pending_sent'] == 1, 'an offline remote Data Collector keeps the counts it could not send');
	as_collector($saved_poller, $saved_connection, false);

	// without both connections nothing is sent, as the database helpers would read a missing one as the local database
	ok(admin_notifications_recover(false, $remote, 2) === false && admin_notifications_recover($main, false, 2) === false, 'recovery without both connections sends nothing and is retried');
	// a batch another recovery holds is left to it
	$other = new PDO('mysql:host=' . $database_hostname . ';port=' . $database_port . ';dbname=' . $database_default, $database_username, $database_password);
	$other->query("SELECT GET_LOCK('cacti_admin_notifications_recovery', 0)");
	ok(admin_notifications_recover($main, $remote, 2) === true && db_fetch_row($main_totals, true, $remote) == $before, 'a recovery leaves the batches another recovery holds');
	$other = null;

	ok(admin_notifications_recover($main, $remote, 2) === true, 'recovery sends what the remote Data Collector recorded while offline');
	ok(db_fetch_cell_prepared('SELECT COUNT(*) FROM admin_notifications_receipts WHERE poller_id = 2 AND hash = ?', [admin_notification_hash('poller_down:88')], '', true, $remote) == 1, 'the main Cacti server keeps the last batch of each instance of the Data Collector');
	$after = db_fetch_row($main_totals, true, $remote);
	ok($after['total_logged'] == $before['total_logged'] + 2 && $after['total_sent'] == $before['total_sent'] + 1, 'the main Cacti server counts the occurrences and sends of the outage');
	ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_down:88')], '', true, $remote) >= time() - 60, 'the main Cacti server continues the debounce interval of the outage');
	$discovery = db_fetch_row('SELECT discovered, frequency, total_logged FROM admin_notifications WHERE pattern = "offline_discovery"', true, $remote);
	ok(is_array($discovery) && cacti_sizeof($discovery) && $discovery['discovered'] == 'on' && $discovery['frequency'] == 600 && $discovery['total_logged'] == 1, 'a notification discovered while offline is registered on the main Cacti server');
	ok(db_fetch_cell('SELECT SUM(pending_logged + pending_sent + recovery_logged + recovery_sent) FROM admin_notifications_state') == 0 && db_fetch_cell('SELECT COUNT(*) FROM admin_notifications_state WHERE recovery_logged > 0 OR recovery_sent > 0') == 0, 'the remote Data Collector keeps nothing it has sent');
	ok(admin_notifications_recover($main, $remote, 2) === true && db_fetch_row($main_totals, true, $remote) == $after, 'a second recovery counts nothing twice');

	// a batch from a recovery that lost its lock, older than the last one applied, is not counted again
	$generation = db_fetch_cell_prepared('SELECT generation FROM admin_notifications_receipts WHERE poller_id = 2 AND hash = ?', [admin_notification_hash('poller_down:88')], '', true, $remote);
	db_execute_prepared('UPDATE admin_notifications_state SET recovery_generation = ?, recovery_logged = 5 WHERE hash = ?', [$generation - 1, admin_notification_hash('poller_down:88')]);
	ok(admin_notifications_recover($main, $remote, 2) === true && db_fetch_row($main_totals, true, $remote) == $after, 'a batch older than the last one applied is not counted again');
	ok(db_fetch_cell_prepared('SELECT recovery_logged FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_down:88')]) == 0, 'a batch older than the last one applied is taken off the remote Data Collector');

	// an instance whose pattern the Data Collector no longer has becomes a discovery on the main Cacti server
	$orphan = 'INSERT INTO admin_notifications_state (hash, notification_id, instance, last_logged, pending_logged) VALUES (?, 999999, ?, 5000, 3)';
	db_execute_prepared($orphan, [admin_notification_hash('orphan_instance'), 'orphan_instance']);
	ok(admin_notifications_recover($main, $remote, 2) === true && db_fetch_cell('SELECT total_logged FROM admin_notifications WHERE pattern = "orphan_instance" AND discovered = "on"', '', true, $remote) == 3, 'an instance without a pattern is registered as a discovery');

	// what can not be registered, written or taken off stays pending for the next recovery
	foreach (['recover_unregistrable', 'recover_unsaved', 'recover_unreset'] as $instance) {
		db_execute_prepared($orphan, [admin_notification_hash($instance), $instance]);
	}
	db_execute("CREATE TRIGGER probe_recover_unregistrable BEFORE INSERT ON admin_notifications FOR EACH ROW BEGIN IF NEW.pattern = 'recover_unregistrable' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'probe'; END IF; END", true, $remote);
	db_execute("CREATE TRIGGER probe_recover_unsaved BEFORE INSERT ON admin_notifications_state FOR EACH ROW BEGIN IF NEW.instance = 'recover_unsaved' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'probe'; END IF; END", true, $remote);
	db_execute("CREATE TRIGGER probe_recover_unreset BEFORE UPDATE ON admin_notifications_state FOR EACH ROW BEGIN IF NEW.instance = 'recover_unreset' AND NEW.pending_logged < OLD.pending_logged THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'probe'; END IF; END");
	ok(admin_notifications_recover($main, $remote, 2) === false, 'a recovery that could not send everything reports it');
	ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications_state WHERE pending_logged + recovery_logged = 3 AND instance IN ("recover_unregistrable", "recover_unsaved", "recover_unreset")') == 3, 'what was not sent stays on the Data Collector for the next recovery');
	ok(db_fetch_cell('SELECT COALESCE(SUM(total_logged), 0) FROM admin_notifications WHERE pattern = "recover_unsaved"', '', true, $remote) == 0, 'an instance whose state was not written adds nothing to the totals');
	db_execute('DROP TRIGGER probe_recover_unregistrable', true, $remote);
	db_execute('DROP TRIGGER probe_recover_unsaved', true, $remote);
	db_execute('DROP TRIGGER probe_recover_unreset');
	db_execute('DELETE FROM admin_notifications_state WHERE instance IN ("recover_unregistrable", "recover_unsaved", "recover_unreset")');

	// a batch the main Cacti server committed, but the Data Collector could not acknowledge, is not counted again
	db_execute_prepared($orphan, [admin_notification_hash('recover_unacked'), 'recover_unacked']);
	db_execute("CREATE TRIGGER probe_recover_unacked BEFORE UPDATE ON admin_notifications_state FOR EACH ROW BEGIN IF NEW.instance = 'recover_unacked' AND NEW.recovery_logged = 0 AND OLD.recovery_logged > 0 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'probe'; END IF; END");
	ok(admin_notifications_recover($main, $remote, 2) === false, 'a batch that was not acknowledged is reported');
	ok(db_fetch_cell('SELECT recovery_logged FROM admin_notifications_state WHERE instance = "recover_unacked"') == 3, 'a batch that was not acknowledged stays staged with its counts');
	db_execute('DROP TRIGGER probe_recover_unacked');
	ok(admin_notifications_recover($main, $remote, 2) === true && db_fetch_cell('SELECT total_logged FROM admin_notifications WHERE pattern = "recover_unacked"', '', true, $remote) == 3, 'a batch sent again after it was committed is counted once');

	db_execute('DELETE FROM admin_notifications_state WHERE instance IN ("poller_down:88", "offline_discovery", "orphan_instance", "recover_unacked")');
	db_execute('DELETE FROM admin_notifications WHERE pattern = "offline_discovery"');

	db_execute('UPDATE admin_notifications SET enabled = "on", custom = "" WHERE pattern = "db_offline"');
	db_execute('UPDATE admin_notifications SET frequency = 7200, custom = "" WHERE pattern = "missing:"');
	db_execute('DROP TABLE IF EXISTS admin_notifications, admin_notifications_state, admin_notifications_receipts', true, $remote);
	ok(admin_notifications_recover($main, $remote, 2) === true, 'a main Cacti server without the tables has nothing to recover');
}

define('IN_CACTI_INSTALL', 1);

// an upgrade works on the database it upgrades, even on an online remote Data Collector
as_collector(2, 'online', $main);
ok(admin_notification_db() === false, 'an upgrade uses its own database');
as_collector($saved_poller, $saved_connection, false);

// the settings based debounce is used before the upgrade
db_execute('DROP TABLE admin_notifications, admin_notifications_state');
admin_notifications_available(true);
ok(debounce_run_notification('legacy_path', 7200) === true, 'legacy fallback sends');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name = "debounce_ab81930f9046b9eb638e262e4039b162"') == 1, 'legacy fallback stores state in settings');

// upgrade migration
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?), (?, ?), (?, ?)', [
	'debounce_b40b73e7ae5738f5225e33261c3c6a3d', json_encode(['id' => 'poller_down:2', 'timestamp' => 1000, 'frequency' => 7200]),
	'debounce_db_offline', '2000',
	'debounce_poller_down:2', '3000',
	'debounce_1c9a44eb2e8eaf3da1eb551da310cce7', '4000',
]);
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?), (?, ?)', [
	'poller_output_debounce', '600',
	'poller_runtime_exceeded', '1200',
	'debounce_249a3f1ca9e4a39f73d488ceaf8dee62', json_encode(['id' => 'poller_output_not_empty', 'timestamp' => 5000, 'frequency' => 600]),
]);
db_execute("REPLACE INTO settings (name, value) VALUES ('ldap_search_account_alert', '6000')");
upgrade_admin_notifications_1_3_0();
ok(admin_notifications_available(true), 'upgrade creates the tables');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name LIKE "debounce\_%"') == 0, 'upgrade deletes the debounce settings');
$r = pattern_row('poller_down:*');
ok($r['last_sent'] == 3000 && $r['total_sent'] == 1, 'migrated ids keep their newest send on the pattern');
ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_down:2')]) == 3000, 'migrated id keeps its own window');
$r = pattern_row('legacy_path');
ok(cacti_sizeof($r) && $r['source'] == 'unknown' && $r['name'] == 'Discovered Debounce', 'an unknown id becomes an exact pattern');
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications') == cacti_sizeof(admin_notification_known()) + 1, 'an id that can not be recovered is skipped');
ok(pattern_row('legacy_path')['discovered'] == 'on', 'an unknown migrated id is a discovery');
ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('ldap_search_account')]) == 6000 && db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name = "ldap_search_account_alert"') == 0, 'the LDAP timer setting moves to its notification');
ok(debounce_run_notification('db_offline', 7200) === true, 'a migrated window that has expired sends');
ok(pattern_row('poller_output_not_empty:*')['frequency'] == 600 && pattern_row('poller_cycle_exceeded:*')['frequency'] == 1200, 'the former interval settings become the pattern intervals');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name IN ("poller_output_debounce", "poller_runtime_exceeded")') == 0, 'the former interval settings are deleted');
ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_output_not_empty:1')]) == 5000, 'the former shared id moves to the main Data Collector id');

$totals = db_fetch_assoc('SELECT id, total_sent, total_logged, last_sent FROM admin_notifications ORDER BY id');
db_execute("REPLACE INTO settings (name, value) VALUES ('debounce_db_offline', '2000')");
upgrade_admin_notifications_1_3_0();
ok(db_fetch_assoc('SELECT id, total_sent, total_logged, last_sent FROM admin_notifications ORDER BY id') == $totals, 'running the migration again counts nothing twice');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name LIKE "debounce\\_%"') == 0, 'the repeated migration still removes the moved setting');

// settings that can not be used, an id raised under its former and current name, and ids that can not be stored
db_execute('DELETE FROM settings WHERE name LIKE "debounce\_%"');
db_execute_prepared('REPLACE INTO settings (name, value) VALUES (?, ?), (?, ?), (?, ?), (?, ?), (?, ?), (?, ?)', [
	'ldap_search_account_alert', 'never',
	'poller_output_debounce', '-1',
	'debounce_poller_runtime_exeeded', '7000',
	'debounce_poller_cycle_exceeded:1', '6500',
	'debounce_probe_unregistrable', '7100',
	'debounce_probe_unmovable', '7200',
]);
db_execute("CREATE TRIGGER probe_unregistrable BEFORE INSERT ON admin_notifications FOR EACH ROW BEGIN IF NEW.pattern = 'probe_unregistrable' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'probe'; END IF; END");
db_execute("CREATE TRIGGER probe_unmovable BEFORE INSERT ON admin_notifications_state FOR EACH ROW BEGIN IF NEW.instance = 'probe_unmovable' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'probe'; END IF; END");
upgrade_admin_notifications_1_3_0();
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name IN ("ldap_search_account_alert", "poller_output_debounce")') == 0, 'settings whose values can not be used are removed');
ok(db_fetch_cell_prepared('SELECT last_sent FROM admin_notifications_state WHERE hash = ?', [admin_notification_hash('poller_cycle_exceeded:1')]) >= 7000, 'an id raised under its former and current name keeps the newest send');
ok(db_fetch_cell('SELECT COUNT(*) FROM settings WHERE name IN ("debounce_probe_unregistrable", "debounce_probe_unmovable")') == 2, 'a setting whose id can not be stored is kept for a later run');
ok(debounce_run_notification('probe_unmovable', 60) === true && debounce_run_notification('probe_unmovable', 60) === true, 'an id whose state can not be written still sends');
db_execute('DROP TRIGGER probe_unregistrable');
db_execute('DROP TRIGGER probe_unmovable');

ok(admin_notification_register('') === false && debounce_run_notification('') === true, 'an id that can not be registered still sends');
ok(admin_notification_parse_pattern(str_repeat('a', 300)) == [str_repeat('a', 255), 'prefix'], 'an id longer than a pattern becomes the prefix that matches it');
$count = db_fetch_cell('SELECT COUNT(*) FROM admin_notifications');
api_plugin_unregister_notification('internal');
ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications') == $count, 'the internal source is never unregistered');
db_execute('DELETE FROM admin_notifications WHERE pattern = "db_offline" AND match_type = "exact"');
debounce_run_notification('db_offline', 7200);
ok(pattern_row('db_offline')['source'] == 'core', 'a core id whose pattern was removed is registered again');

if (getenv('CACTI_ADMIN_NOTIFICATIONS_REMOTE_DB')) {
	$remote_count = db_fetch_cell('SELECT COUNT(*) FROM admin_notifications', '', true, $remote);
	db_execute('DELETE FROM admin_notifications WHERE pattern = "db_offline"');
	db_execute('RENAME TABLE admin_notifications_state TO probe_state_hidden');
	replicate_out_admin_notifications($remote, 2);
	db_execute('RENAME TABLE probe_state_hidden TO admin_notifications_state');
	ok(db_fetch_cell('SELECT COUNT(*) FROM admin_notifications', '', true, $remote) == $remote_count, 'a main database without the tables replicates nothing');
}

print ($fail ? "$fail FAILURES" : 'ALL PASSED') . PHP_EOL;

exit($fail ? 1 : 0);
