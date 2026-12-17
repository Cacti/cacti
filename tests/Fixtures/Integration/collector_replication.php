<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

if (PHP_SAPI !== 'cli' || !getenv('CACTI_TEST_DB_HOST')) {
	exit(1);
}

$root = dirname(__DIR__, 3);
require_once $root . '/tests/Helpers/SourceSlice.php';
require_once $root . '/include/global_constants.php';
require_once $root . '/lib/database.php';
require_once $root . '/lib/poller.php';

foreach (['array_rekey', 'cacti_count', 'cacti_sizeof', 'cacti_object_hash', 'clean_up_lines'] as $function) {
	cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
}

function check_result(mixed $expected, mixed $actual, string $label) : void {
	if ($actual !== $expected) {
		throw new RuntimeException($label . ': expected ' . json_encode($expected) . ', got ' . json_encode($actual));
	}
}

function cacti_log(string $message, bool $output = false, string $facility = 'CMDPHP', mixed $level = '') : void {
	if ($facility === 'REPLICATE') {
		$GLOBALS['replication_messages'][] = $message;
	}
}

function cacti_debug_backtrace(...$args) : void {
	// The missing source table deliberately triggers the database error logger.
}

// A collector syncing its own ID uses its open local connection as the destination.
define('POLLER_ID', 2);
define('CACTI_WEB', false);

$database_hostname = getenv('CACTI_TEST_DB_HOST');
$database_port     = (int) getenv('CACTI_TEST_DB_PORT');
$user              = getenv('CACTI_TEST_DB_USER');
$password          = getenv('CACTI_TEST_DB_PASS');
$dsn               = "mysql:host=$database_hostname;port=$database_port;charset=utf8mb4";
$admin             = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$prefix            = 'cacti_replication_' . bin2hex(random_bytes(8));
$database_default  = $prefix . '_source';
$destination       = $prefix . '_collector';
$owned             = [];

try {
	foreach ([$database_default, $destination] as $name) {
		$admin->exec("CREATE DATABASE `$name`");
		$owned[] = $name;
	}

	$source          = new PDO("$dsn;dbname=$database_default", $user, $password);
	$local_db_cnn_id = new PDO("$dsn;dbname=$destination", $user, $password);

	$database_sessions["$database_hostname:$database_port:$database_default"] = $source;

	foreach ([$source, $local_db_cnn_id] as $connection) {
		foreach (['plugin_config', 'plugin_hooks', 'plugin_realms'] as $table) {
			$connection->exec("CREATE TABLE $table (id INT PRIMARY KEY) ENGINE=InnoDB");
		}
	}

	$source->exec('CREATE TABLE poller_item (poller_id INT, action INT)');
	$source->exec('CREATE TABLE poller (id INT, snmp INT, script INT, server INT)');
	$source->exec('INSERT INTO plugin_hooks VALUES (10), (20)');
	$source->exec('INSERT INTO plugin_realms VALUES (30)');
	$local_db_cnn_id->exec('INSERT INTO plugin_hooks VALUES (99)');

	$hooks = static fn () : array => array_map('intval', $local_db_cnn_id->query('SELECT id FROM plugin_hooks ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));

	$replication_messages = [];
	check_result(true, replicate_out(2, 'plugins'), 'Replication completed');
	check_result([10, 20], $hooks(), 'Populated source replaced collector hooks');

	$source->exec('DELETE FROM plugin_hooks');
	check_result(true, replicate_out(2, 'plugins'), 'Replication completed');
	check_result([], $hooks(), 'Empty source cleared collector hooks');
	check_result([], $replication_messages, 'Successful reads produced no warnings');

	$local_db_cnn_id->exec('INSERT INTO plugin_hooks VALUES (99)');
	$local_db_cnn_id->exec('DELETE FROM plugin_realms');
	$source->exec('DROP TABLE plugin_hooks');
	check_result(false, db_fetch_assoc('SELECT * FROM plugin_hooks', false), 'Missing source table returned a read error');
	check_result(true, replicate_out(2, 'plugins'), 'Replication completed');
	check_result([99], $hooks(), 'Failed read preserved collector hooks');
	check_result(30, (int) $local_db_cnn_id->query('SELECT id FROM plugin_realms')->fetchColumn(), 'Following table replicated');
	check_result(1, count(preg_grep('/WARNING:.*plugin_hooks.*2/', $replication_messages)), 'One warning named the table and collector');

	// The data class copies the collector's own rows with filtered reads, using the tables from cacti.sql.
	$schema      = (string) file_get_contents($root . '/cacti.sql');
	$data_tables = ['host_snmp_query', 'poller_command', 'host', 'host_errors', 'host_snmp_cache', 'host_value_cache', 'poller_reindex',
		'poller_item', 'data_local', 'graph_local', 'data_template_data', 'data_template_rrd', 'graph_templates_item', 'data_input_data'];

	foreach ([$source, $local_db_cnn_id] as $connection) {
		$connection->exec("SET SESSION sql_mode = ''");

		foreach ($data_tables as $table) {
			check_result(1, preg_match('/^CREATE TABLE `' . $table . '` \(.*?;$/ms', $schema, $create), 'cacti.sql defines ' . $table);
			$connection->exec("DROP TABLE IF EXISTS `$table`");
			$connection->exec($create[0]);
		}
	}

	$source->exec("INSERT INTO host (id, poller_id, description, hostname) VALUES (1, 2, 'collector device', '192.0.2.1')");
	$source->exec("INSERT INTO host_snmp_cache (host_id, snmp_query_id, field_name, field_value, snmp_index, oid) VALUES (1, 1, 'ifName', 'eth0', '1', '.1.3.6.1.2.1.31.1.1.1.1.1')");
	$local_db_cnn_id->exec('INSERT INTO host_errors (host_id, poller_id, errors) VALUES (1, 2, 7)');
	$source->exec('DROP TABLE host_errors');

	$replication_messages = [];
	check_result(true, replicate_out(2, 'data'), 'Data replication completed');
	check_result(7, (int) $local_db_cnn_id->query('SELECT errors FROM host_errors WHERE host_id = 1')->fetchColumn(), 'Failed read preserved collector host errors');
	check_result('eth0', $local_db_cnn_id->query('SELECT field_value FROM host_snmp_cache WHERE host_id = 1')->fetchColumn(), 'Table after the failed read replicated');
	check_result(1, count(preg_grep('/WARNING:.*host_errors.*2/', $replication_messages)), 'One warning named the data table and collector');

	// Only the poller items that the main server no longer has are removed, whatever their last_updated is.
	$items = static fn () : string => (string) $local_db_cnn_id->query("SELECT GROUP_CONCAT(local_data_id, ':', rrd_name ORDER BY local_data_id, rrd_name) FROM poller_item")->fetchColumn();

	$source->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name, last_updated) VALUES (1, 2, 'in', '2026-01-01'), (2, 2, 'Value', '2026-01-02'), (3, 3, 'value', NOW()), (4, 2, '', '2026-01-01')");
	$local_db_cnn_id->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name, last_updated) VALUES (1, 2, 'out', NOW()), (2, 2, 'value', '2026-01-02'), (3, 2, 'value', NOW())");
	$local_db_cnn_id->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name) SELECT 1000 + seq, 2, 'old' FROM seq_1_to_1200");

	$replication_messages = [];
	check_result(true, replicate_out(2, 'data'), 'Poller item replication completed');
	check_result('1:in,2:Value,4:', str_replace('2:value', '2:Value', $items()), 'Only the current poller items stay on the collector');

	// an item that is saved on both servers while the synchronization runs stays, and a failed read removes nothing
	foreach ([$source, $local_db_cnn_id] as $connection) {
		$connection->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name) VALUES (5, 2, 'saved')");
	}

	$local_db_cnn_id->exec("INSERT INTO poller_item (local_data_id, poller_id, rrd_name) VALUES (6, 2, 'stale')");
	$before = $items();
	$local_db_cnn_id->exec('RENAME TABLE poller_item TO hidden');
	replicate_out_stale_poller_items($local_db_cnn_id, 2);
	$local_db_cnn_id->exec('RENAME TABLE hidden TO poller_item');
	check_result($before, $items(), 'A failed collector read leaves the existing items intact');

	$source->exec('RENAME TABLE poller_item TO hidden');
	replicate_out_stale_poller_items($local_db_cnn_id, 2);
	check_result('1:in,2:Value,4:,5:saved,6:stale', str_replace('2:value', '2:Value', $items()), 'A failed read removes no poller item');
	$source->exec('RENAME TABLE hidden TO poller_item');
	replicate_out_stale_poller_items($local_db_cnn_id, 2);
	check_result('1:in,2:Value,4:,5:saved', str_replace('2:value', '2:Value', $items()), 'An item saved during the synchronization stays');
} finally {
	foreach ($owned as $name) {
		$admin->exec("DROP DATABASE `$name`");
	}
}

print "Collector replication passed\n";
