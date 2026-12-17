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
// cacti_log() is left undefined, so any SQL error stops the run with a fatal error.
if (PHP_SAPI !== 'cli') {
	exit;
}

$root = dirname(__DIR__, 2);
require $root . '/tests/Helpers/FixtureCoverage.php';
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

foreach (['graph_templates', 'graph_templates_item', 'data_template_rrd', 'poller_item', 'plugin_config', 'host', 'snmp_query', 'host_snmp_query',
	'host_graph', 'graph_tree', 'graph_tree_items', 'graph_local', 'data_local', 'data_template', 'graph_template_input', 'automation_devices'] as $table) {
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

// Run one unchanged statement from a script body with fixture locals; returns the resulting locals.
function statement(string $file, string $start, array $locals) : array {
	return \cacti_fixture_source_block($GLOBALS['root'] . '/' . $file, __NAMESPACE__, '/^\t*(' . preg_quote($start, '/') . '.*?\);)$/ms', $locals);
}

$db->exec("INSERT INTO host (id, hostname, description) VALUES (7, 'h7', 'h7'), (8, 'h8', 'h8')");
$db->exec("INSERT INTO snmp_query (id, hash, name) VALUES (4, 'q4', 'Interfaces')");
$db->exec("INSERT INTO graph_tree (id, name) VALUES (1, 'plain'), (2, 'o''tree')");
$db->exec('INSERT INTO graph_tree_items (id, graph_tree_id) VALUES (11, 1), (12, 2)');
$db->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (21, 7, 1), (22, 8, 1), (23, 7, 2)');
$db->exec('INSERT INTO data_template (id, hash, name) VALUES (5, \'dt5\', \'Traffic\')');
$db->exec('INSERT INTO data_local (id, host_id, data_template_id) VALUES (31, 7, 5), (32, 8, 5)');
$db->exec("INSERT INTO graph_template_input (id, graph_template_id, hash, name) VALUES (41, 1, '', 'in')");
$db->exec("INSERT INTO automation_devices (id, network_id, hostname, ip, sysName, sysDescr) VALUES (1, 1, 'a', '192.0.2.1', 'a1', 'd1'), (2, 1, 'b', '192.0.2.2', 'b1', 'd2'), (3, 1, 'c', '192.0.2.3', 'c1', 'd3')");

// cli/add_data_query.php: lookups and the association insert.
check(statement('cli/add_data_query.php', '$host_name = db_fetch_cell_prepared', ['host_id' => 7])['host_name'] === 'h7', 'add_data_query host lookup');
check(statement('cli/add_data_query.php', '$data_query_name = db_fetch_cell_prepared', ['data_query_id' => 4])['data_query_name'] === 'Interfaces', 'add_data_query query lookup');
$link = ['host_id' => 7, 'data_query_id' => 4, 'reindex_method' => 1];
check(empty(statement('cli/add_data_query.php', '$exists_already = db_fetch_cell_prepared', $link)['exists_already']), 'add_data_query found a missing association');
statement('cli/add_data_query.php', "db_execute_prepared('REPLACE INTO host_snmp_query", $link);
check(statement('cli/add_data_query.php', '$exists_already = db_fetch_cell_prepared', $link)['exists_already'] == 7, 'add_data_query association was not stored');

// cli/add_graph_template.php: lookups and the association insert.
check(statement('cli/add_graph_template.php', '$host_name = db_fetch_cell_prepared', ['host_id' => 8])['host_name'] === 'h8', 'add_graph_template host lookup');
check(statement('cli/add_graph_template.php', '$graph_template_name = db_fetch_cell_prepared', ['graph_template_id' => 2])['graph_template_name'] === 'gt2', 'add_graph_template template lookup');
$link = ['host_id' => 8, 'graph_template_id' => 2];
check(empty(statement('cli/add_graph_template.php', '$exists_already = db_fetch_cell_prepared', $link)['exists_already']), 'add_graph_template found a missing association');
statement('cli/add_graph_template.php', "db_execute_prepared('replace into host_graph", $link);
check(statement('cli/add_graph_template.php', '$exists_already = db_fetch_cell_prepared', $link)['exists_already'] == 8, 'add_graph_template association was not stored');

// cli/add_tree.php: a tree name carrying a quote is matched as a value.
check(statement('cli/add_tree.php', '$existsAlready = db_fetch_cell_prepared', ['name' => "o'tree"])['existsAlready'] == 2, 'add_tree did not find a quoted tree name');
check(empty(statement('cli/add_tree.php', '$existsAlready = db_fetch_cell_prepared', ['name' => 'absent'])['existsAlready']), 'add_tree matched an absent tree');
check(statement('cli/add_tree.php', '$parentNodeExists = db_fetch_cell_prepared', ['treeId' => 2, 'parentNode' => 12])['parentNodeExists'] == 12, 'add_tree parent lookup');
check(empty(statement('cli/add_tree.php', '$parentNodeExists = db_fetch_cell_prepared', ['treeId' => 1, 'parentNode' => 12])['parentNodeExists']), 'add_tree accepted a parent from another tree');
check(cacti_sizeof(statement('cli/add_tree.php', '$graphs = db_fetch_assoc_prepared', ['graphId' => 22])['graphs']) === 1, 'add_tree graph lookup');

// cli/repair_graphs.php: the optional host filter changes the placeholder list.
check(array_column(statement('cli/repair_graphs.php', '$graph = db_fetch_assoc_prepared', ['graph_template_id' => 1])['graph'], 'id') == [21, 22], 'repair_graphs without a host');
check(array_column(statement('cli/repair_graphs.php', '$graph = db_fetch_assoc_prepared', ['graph_template_id' => 1, 'host_id' => 8])['graph'], 'id') == [22], 'repair_graphs with a host');
check(array_column(statement('cli/repair_graphs.php', '$ds = db_fetch_assoc_prepared', ['g' => ['host_id' => 8], 'data_template_id' => 5])['ds'], 'id') == [32], 'repair_graphs data source lookup');
check(cacti_sizeof(statement('cli/repair_graphs.php', '$rrd_data = db_fetch_assoc_prepared', ['ds' => ['id' => 2]])['rrd_data']) === 1, 'repair_graphs rrd lookup');

// cli/repair_templates.php: name lookups and hash updates.
check(statement('cli/repair_templates.php', "\$template_name = db_fetch_cell_prepared('SELECT name FROM data_template", ['id' => ['data_template_id' => 5]])['template_name'] === 'Traffic', 'repair_templates data template lookup');
check(statement('cli/repair_templates.php', "\$template_name = db_fetch_cell_prepared('SELECT name FROM graph_templates", ['id' => ['graph_template_id' => 3]])['template_name'] === 'gt3', 'repair_templates graph template lookup');
statement('cli/repair_templates.php', "db_execute_prepared('UPDATE data_template_rrd", ['hash' => 'abc', 'template' => ['id' => 20]]);
check(db_fetch_cell_prepared('SELECT hash FROM data_template_rrd WHERE id = ?', [20]) === 'abc', 'repair_templates data template hash update');
statement('cli/repair_templates.php', "db_execute_prepared('UPDATE graph_template_input", ['hash' => 'def', 'template' => ['id' => 41]]);
check(db_fetch_cell_prepared('SELECT hash FROM graph_template_input WHERE id = ?', [41]) === 'def', 'repair_templates graph input hash update');

// cli/rrdresize.php: data template validation.
check(statement('cli/rrdresize.php', '$data_template_id__valid = db_fetch_cell_prepared', ['data_template_id' => 5])['data_template_id__valid'] == 5, 'rrdresize accepted template');
check(empty(statement('cli/rrdresize.php', '$data_template_id__valid = db_fetch_cell_prepared', ['data_template_id' => 6])['data_template_id__valid']), 'rrdresize accepted a missing template');

// automation_devices.php: the selected device list, as the chk_ regex leaves it.
check(array_column(statement('automation_devices.php', '$devices = db_fetch_assoc_prepared', ['iarray' => ['1', '3']])['devices'], 'sysName') == ['a1', 'c1'], 'automation device list selected the wrong rows');

print json_encode(['passed' => $GLOBALS['passed']]);
