<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

namespace CactiBindSqlValuesFixture;

use PDO;
use RuntimeException;

// Run only against a disposable server with CREATE DATABASE permission. The
// unchanged production functions run real SQL in a unique test database.
// A failed query returns no rows, so each count check also catches SQL errors.
if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 2);
require $root . '/tests/Helpers/SourceSlice.php';
require $root . '/include/global_constants.php';
require $root . '/lib/database.php';

if (!defined('CACTI_PATH_CLI')) {
	define('CACTI_PATH_CLI', $root . '/cli');
}

$GLOBALS['spawned'] = [];
$GLOBALS['debug']   = false;

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new RuntimeException($message);
	}

	$GLOBALS['passed']++;
}

// kill_spikes() runs removespikes.php for each file; record the command instead.
function exec(string $command) : string {
	$GLOBALS['spawned'][] = $command;

	return 'NOTE: Spikes Found and Remediated';
}

function debug(string $message) : void {
}

function read_config_option(string $name, bool $force = false) : mixed {
	return 'php';
}

function cacti_escapeshellcmd(string $string) : string {
	return \escapeshellcmd($string);
}

function cacti_escapeshellarg(string $string, bool $quote = true) : string {
	return \escapeshellarg($string);
}

foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

cacti_fixture_source_function($root . '/poller_spikekill.php', 'kill_spikes', __NAMESPACE__);
cacti_fixture_source_function($root . '/plugins.php', 'plugin_required_for_others', __NAMESPACE__);

$database_hostname                 = getenv('CACTI_TEST_DB_HOST') ?: '127.0.0.1';
$database_port                     = getenv('CACTI_TEST_DB_PORT') ?: '3306';
$database_default                  = 'cacti_bind_' . bin2hex(random_bytes(8));
$database_username                 = getenv('CACTI_TEST_DB_USER') ?: 'root';
$database_password                 = getenv('CACTI_TEST_DB_PASS') ?: '';
$db                                = new PDO("mysql:host=$database_hostname;port=$database_port;charset=utf8mb4", $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$GLOBALS['database_hostname']      = $database_hostname;
$GLOBALS['database_port']          = $database_port;
$GLOBALS['database_default']       = $database_default;
$GLOBALS['database_total_queries'] = 0;
$GLOBALS['config']                 = ['is_web' => false, 'poller_id' => 1];
$db->exec("CREATE DATABASE `$database_default`");
register_shutdown_function(static function () use ($db, $database_default) : void {
	$db->exec("DROP DATABASE `$database_default`");
});
$db->exec("USE `$database_default`");
$GLOBALS['database_sessions'] = ["$database_hostname:$database_port:$database_default" => $db];
$GLOBALS['passed']            = 0;

// Use checked-in installation DDL instead of maintaining a second schema.
$schema = file_get_contents($root . '/cacti.sql');

foreach (['graph_templates', 'graph_templates_item', 'data_template_rrd', 'poller_item', 'plugin_config'] as $table) {
	check((bool) preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $schema, $match), 'Missing installation table ' . $table);
	$db->exec($match[0]);
}

// Graph templates 1 to 3 each own one data source with its own RRD file.
foreach ([1, 2, 3] as $id) {
	db_execute_prepared('INSERT INTO graph_templates (id, hash, name) VALUES (?, ?, ?)', [$id, md5('gt' . $id), 'gt' . $id]);
	db_execute_prepared('INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES (?, ?, ?)', [$id * 10, $id, 'traffic']);
	db_execute_prepared('INSERT INTO graph_templates_item (graph_template_id, task_item_id) VALUES (?, ?)', [$id, $id * 10]);
	db_execute_prepared("INSERT INTO poller_item (local_data_id, rrd_name, rrd_path, arg1) VALUES (?, 'traffic', ?, '')", [$id, '/rra/ds_' . $id . '.rrd']);
}

// An IN list with string ids and non sequential keys, as explode() and filters leave it.
$found = 0;
check(kill_spikes([5 => '1', 9 => '3'], $found) === 2, 'Spikekill selected the wrong number of files');
check($found === 2, 'Spikekill did not count each remediated file');
check(cacti_sizeof(preg_grep('/ds_2\.rrd/', $GLOBALS['spawned'])) === 0, 'Spikekill touched a template outside the list');

// A single element list matches only that template.
$GLOBALS['spawned'] = [];
$found              = 0;
check(kill_spikes(['2'], $found) === 1 && $found === 1, 'Spikekill single template returned the wrong count');
check(cacti_sizeof(preg_grep('/ds_2\.rrd/', $GLOBALS['spawned'])) === 1, 'Spikekill missed the selected template');

// plugins.php lists plugins from a copy of plugin_config shaped like its temporary table.
$db->exec('CREATE TABLE plugin_list LIKE plugin_config');
$db->exec("ALTER TABLE plugin_list CHANGE COLUMN directory plugin varchar(32) NOT NULL default '', ADD COLUMN requires varchar(80) DEFAULT NULL");
$db->exec("INSERT INTO plugin_list (plugin, name, status, requires) VALUES ('thold', 'Thold', 1, 'monitor'), ('o\\'dir', 'Odd', 4, 'needs_o''dir_plugin'), ('off', 'Off', 0, 'monitor')");
check(plugin_required_for_others(['plugin' => 'monitor'], 'plugin_list') === 'Thold', 'Plugin dependency lookup returned the wrong plugins');
check(plugin_required_for_others(['plugin' => "o'dir"], 'plugin_list') === "O'dir", 'Plugin dependency lookup did not match a quoted plugin name');
check(plugin_required_for_others(['plugin' => 'absent'], 'plugin_list') === false, 'Plugin dependency lookup matched an absent plugin');

print json_encode(['passed' => $GLOBALS['passed']]);
