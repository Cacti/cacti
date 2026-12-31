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
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 | This code is designed, written, and maintained by the Cacti Group. See  |
 | about.php and/or the AUTHORS file for specific developer information.   |
 +-------------------------------------------------------------------------+
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
 */

/*
 * Delete "device 0" with lib/api_device.php against a database made from
 * cacti.sql on the server CACTI_PROCESS_TEST_DSN, and print the rows left as
 * JSON. Graphs and Data Sources without a device have host_id 0.
 */
if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

$root = dirname(__DIR__, 3);

require_once $root . '/tests/Helpers/FixtureCoverage.php';
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';
require_once $root . '/lib/api_device.php';
require_once $root . '/lib/api_graph.php';
require_once $root . '/lib/api_data_source.php';
require_once $root . '/lib/poller.php';

foreach (['array_rekey', 'cacti_count', 'cacti_object_hash', 'cacti_sizeof', 'clean_up_lines', 'sanitize_unserialize_selected_items'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

define('POLLER_ID', 1);

// side effects of a removal that do not decide which rows go
function __(string $text, mixed ...$args) : string {
	return $text;
}

function raise_message(string $id, string $text = '', int $level = 0) : void {
	print "message $id\n";
}

function api_plugin_hook_function(string $name, mixed $data = null) : mixed {
	return $data;
}

function object_cache_get_totals(string $class, mixed $ids, bool $diff = false) : void {
}

function object_cache_update_totals(string $type) : void {
}

function reset_tree_visible_branches() : void {
}

function set_config_option(string $name, mixed $value) : void {
}

function read_config_option(string $name) : string {
	return '';
}

preg_match('/host=([^;]+)(?:;port=(\d+))?/', getenv('CACTI_PROCESS_TEST_DSN') ?: 'host=' . getenv('CACTI_DQ_DB_HOST') . ';port=' . getenv('CACTI_DQ_DB_PORT'), $server);

$database_hostname = $server[1];
$database_port     = (int) ($server[2] ?? 3306);
$database_username = getenv('CACTI_TEST_MYSQL_USER') ?: 'root';
$database_password = getenv('CACTI_TEST_MYSQL_PASS') ?: 'root';
$database_persist  = false;
$database_default  = 'cacti_zero_' . bin2hex(random_bytes(6));
$admin             = new PDO("mysql:host=$database_hostname;port=$database_port", $database_username, $database_password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$admin->exec("CREATE DATABASE $database_default");

try {
	$admin->exec("USE $database_default");
	$admin->exec("SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION'");

	preg_match_all('/^CREATE TABLE .*?;$/ms', file_get_contents($root . '/cacti.sql'), $tables);

	foreach ($tables[0] as $table) {
		$admin->exec($table);
	}

	db_connect_real($database_hostname, $database_username, $database_password, $database_default, 'mysql', $database_port, 0);

	// device 5 has a graph; graph 20 and data sources 100 and 101 belong to no device
	$seed = static function () use ($admin) : void {
		foreach (['host', 'graph_local', 'graph_templates_graph', 'graph_templates_item', 'data_local', 'data_template_data', 'data_template_rrd'] as $table) {
			$admin->exec("DELETE FROM $table");
		}

		$admin->exec("INSERT INTO host (id, description, poller_id) VALUES (5, 'device', 1)");

		foreach ([100 => 0, 101 => 0, 500 => 5] as $id => $host) {
			$admin->exec("INSERT INTO data_local (id, host_id) VALUES ($id, $host)");
			$admin->exec("INSERT INTO data_template_data (local_data_id, name, name_cache, active) VALUES ($id, 'ds', 'ds', 'on')");
			$admin->exec("INSERT INTO data_template_rrd (id, local_data_id, data_source_name) VALUES ($id, $id, 'value')");
		}

		foreach ([20 => [0, 101], 50 => [5, 500]] as $id => [$host, $item]) {
			$admin->exec("INSERT INTO graph_local (id, host_id) VALUES ($id, $host)");
			$admin->exec("INSERT INTO graph_templates_graph (local_graph_id, title, title_cache) VALUES ($id, 'graph', 'graph')");
			$admin->exec("INSERT INTO graph_templates_item (local_graph_id, task_item_id) VALUES ($id, $item)");
		}
	};

	$left = static function () use ($admin) : array {
		$ids = static fn (string $table) : array => array_map(intval(...), $admin->query("SELECT id FROM $table ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));

		$active = array_map(intval(...), $admin->query("SELECT local_data_id FROM data_template_data WHERE active = 'on' ORDER BY local_data_id")->fetchAll(PDO::FETCH_COLUMN));

		return ['hosts' => $ids('host'), 'graphs' => $ids('graph_local'), 'data sources' => $ids('data_local'), 'active' => $active];
	};

	$result = [];

	// what the Devices page passes to the delete action
	foreach (['zero' => 'a:1:{i:0;i:0;}', 'empty string' => 'a:1:{i:0;s:0:"";}'] as $name => $selected) {
		$seed();
		api_device_remove_multi(sanitize_unserialize_selected_items($selected), 2);
		$result[$name] = $left();
	}

	// delete type 1 keeps the data sources and disables those of the device
	$seed();
	api_device_remove_multi(sanitize_unserialize_selected_items('a:1:{i:0;i:0;}'), 1);
	$result['zero, keeping data sources'] = $left();

	// api_device_remove() also clears poller commands and writes a device cache hash
	foreach (['zero' => 0, 'negative' => -1, 'real' => 5] as $name => $device) {
		$seed();
		$admin->exec('DELETE FROM poller_command');
		$admin->exec("DELETE FROM settings WHERE name LIKE 'poller_replicate_device_cache_crc%'");
		$admin->exec("INSERT INTO poller_command (poller_id, action, command) VALUES (1, 1, '0:1')");

		api_device_remove($device);

		$result["single device, $name"] = $left() + [
			'poller commands'     => $admin->query('SELECT command FROM poller_command')->fetchAll(PDO::FETCH_COLUMN),
			'device cache hashes' => $admin->query("SELECT name FROM settings WHERE name LIKE 'poller_replicate_device_cache_crc%'")->fetchAll(PDO::FETCH_COLUMN),
		];
	}

	$seed();
	api_device_remove_multi(sanitize_unserialize_selected_items('a:2:{i:0;i:0;i:1;i:5;}'), 2);
	$result['zero and a device'] = $left();

	print json_encode($result) . PHP_EOL;
} finally {
	// a failed removal leaves its transaction open, which would block the drop
	db_close();
	$admin->exec("DROP DATABASE IF EXISTS $database_default");
}
