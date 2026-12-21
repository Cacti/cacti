<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
declare(strict_types = 1);
namespace Cacti\Fixture\ExporterReplication;

$root = dirname(__DIR__, 2);
require $root . '/include/config.php';

if (getenv('CACTI_SNMP_INTEGRATION') !== '1' || !str_starts_with($database_default, 'cacti_snmp_') ||
	(!str_starts_with($database_hostname, '/tmp/cacti-snmp-fixture-') && $database_hostname !== '127.0.0.1')) {
	throw new \RuntimeException('Task-owned native database required.');
}
putenv('CACTI_TEST_BOOTSTRAP=0');
require $root . '/include/cli_check.php';

/** Only the database/network boundary is substituted; both replication functions run unchanged. */
final class FixtureConnections {
	public static \PDO $primary;
	public static \PDO $remote;
	public static int $affected = 0;
}
function poller_connect_to_remote($id) {
	return FixtureConnections::$remote;
}
function replicate_log(...$arguments): void {
}
function cacti_log(...$arguments): void {
}
function cacti_sizeof($value): int {
	return is_array($value) ? count($value) : 0;
}
function db_fetch_assoc($sql): array {
	return FixtureConnections::$primary->query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}
function db_fetch_row_prepared(...$arguments): array {
	return [];
} // Poller statistics are outside this settings-only scenario.
function db_fetch_row($sql, $log = true, $connection = false): array|false {
	return $connection->query($sql)->fetch(\PDO::FETCH_ASSOC);
}
function db_fetch_cell($sql, $column = '', $log = true, $connection = false): mixed {
	return $connection->query($sql)->fetchColumn();
}
function db_qstr($value): string {
	return FixtureConnections::$primary->quote((string) $value);
}
function db_column_exists($table, $column, $autocreate = false, $connection = false): bool {
	if ($table !== 'settings') {
		throw new \RuntimeException('Unexpected replication table.');
	}

	return in_array($column, array_column($connection->query('SHOW COLUMNS FROM settings')->fetchAll(\PDO::FETCH_ASSOC), 'Field'), true);
}
function db_execute($sql, $log = true, $connection = false): bool {
	FixtureConnections::$affected = $connection->exec($sql);

	return true;
}
function db_affected_rows($connection): int {
	return FixtureConnections::$affected;
}

if (($argv[2] ?? '') !== hash_file('sha256', $root . '/lib/poller.php')) {
	throw new \RuntimeException('Replication source changed after extraction.');
}
$definitions = json_decode(base64_decode($argv[1] ?? '', true), true, 512, JSON_THROW_ON_ERROR);

if (!is_array($definitions) || count($definitions) !== 2) {
	throw new \RuntimeException('Missing extracted production functions.');
}

foreach ($definitions as $definition) {
	if (!is_string($definition)) {
		throw new \RuntimeException('Invalid production function source.');
	}
	eval('namespace ' . __NAMESPACE__ . '; ' . $definition);
}
$transport = str_starts_with($database_hostname, '/') ? 'unix_socket=' . $database_hostname : 'host=127.0.0.1;port=' . $database_port;
$dsn       = 'mysql:' . $transport . ';dbname=' . $database_default . ';charset=utf8mb4';

foreach (['primary', 'remote'] as $role) {
	$connection = new \PDO($dsn, $database_username, $database_password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
	// Each connection gets its own temporary copy of the actual branch settings schema.
	$definition = $connection->query('SHOW CREATE TABLE settings')->fetch(\PDO::FETCH_NUM);

	if (!is_array($definition) || !is_string($definition[1] ?? null) || !str_starts_with($definition[1], 'CREATE TABLE ')) {
		throw new \RuntimeException('Cannot read native settings schema.');
	}
	$connection->exec('CREATE TEMPORARY TABLE ' . substr($definition[1], strlen('CREATE TABLE ')));
	FixtureConnections::${$role} = $connection;
}
$families = ['gpu'=>'path_gpu_exporter_42_nvidia', 'host'=>'path_host_exporter_42_node_host', 'amd'=>'path_amd_smi_42', 'ib'=>'path_ib_exporter_42_node_ib'];
$primary  = ['gpu_exporter_42_nvidia'=>'primary-A', 'max_data_query_field_length'=>'255'];
$remote   = ['gpu_exporter_42_nvidia'=>'collector-B', 'max_data_query_field_length'=>'128'];

foreach ($families as $key) {
	$primary[$key] = '{"url":"https://primary-a.example/metrics"}';
	$remote[$key]  = '{"url":"https://collector-b.example/metrics"}';
}

foreach (['primary'=>$primary, 'remote'=>$remote] as $role=>$values) {
	$insert = FixtureConnections::${$role}->prepare('INSERT INTO settings (name,value) VALUES (?,?)');

	foreach ($values as $key=>$value) {
		$insert->execute([$key, $value]);
	}
}

if (!replicate_out(2, 'settings')) {
	throw new \RuntimeException('Native settings replication failed.');
}
$first  = FixtureConnections::$remote->query('SELECT name,value FROM settings ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);
$result = ['legacy_endpoint_overwritten'=> $first['gpu_exporter_42_nvidia']      === 'primary-A',
	'ordinary_setting_updated'             => $first['max_data_query_field_length'] === '255', 'collector_endpoints_retained'=>[]];

foreach ($families as $family=>$key) {
	$result['collector_endpoints_retained'][$family] = $first[$key] === $remote[$key];
}

if (!replicate_out(2, 'settings')) {
	throw new \RuntimeException('Repeated native settings replication failed.');
}
$result['repeated_sync_idempotent'] = $first === FixtureConnections::$remote->query('SELECT name,value FROM settings ORDER BY name')->fetchAll(\PDO::FETCH_KEY_PAIR);
print json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
