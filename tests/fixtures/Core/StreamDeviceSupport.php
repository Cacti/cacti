<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.
namespace Cacti\Test\StreamDeviceSupport;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require_once dirname(__DIR__, 2) . '/Helpers/FixtureCoverage.php';
require_once dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require_once dirname(__DIR__, 3) . '/include/global_constants.php';

/*
 * PR #9350: a Stream Device is fed by a receiver, so the pollers skip it and
 * the Device pages keep its Data Collector.  db_connect_real() applies its
 * session settings to the connection it opens, not to the default one a
 * remote Data Collector already holds.  The 1.3.0 upgrade removes the input
 * data cacti.sql shipped for data templates it did not include.
 */

if (!defined('POLLER_ID')) {
	define('POLLER_ID', 3);
}

$root = realpath(dirname(__DIR__, 3));

function check(bool $condition, string $message) : void {
	if (!$condition) {
		throw new \RuntimeException($message);
	}
}

function cacti_sizeof(mixed $value) : int {
	return is_array($value) || $value instanceof \Countable ? count($value) : 0;
}

function __(string $text, mixed ...$args) : string {
	return $args ? sprintf($text, ...$args) : $text;
}

// db_connect_real() resolves PDO in this namespace, so no server is needed
class PDO {
	public const ATTR_PERSISTENT = \PDO::ATTR_PERSISTENT;
	public const ATTR_TIMEOUT    = \PDO::ATTR_TIMEOUT;

	public function __construct(public string $dsn, mixed ...$args) {
	}
}

function cacti_object_hash(object $object) : string {
	return spl_object_hash($object);
}

function db_get_global_variable(string $variable, mixed $db_conn = false) : mixed {
	return '10.11.6-MariaDB';
}

function record(string $call, mixed $db_conn) : void {
	$GLOBALS['fixture_calls'][] = [$call, $db_conn];
}

function db_fetch_cell(string $sql, string $col_name = '', bool $log = true, mixed $db_conn = false) : mixed {
	if (str_contains($sql, '@@sql_mode')) {
		record('sql_mode', $db_conn);

		return 'STRICT_TRANS_TABLES,NO_ZERO_DATE';
	}

	return '1';
}

function db_execute_prepared(string $sql, array $params = [], bool $log = true, mixed $db_conn = false) : bool {
	record($sql . ' ' . implode(',', $params), $db_conn);

	return true;
}

function db_column_exists(string $table, string $column, bool $log = true, mixed $db_conn = false) : bool {
	record("column $table.$column", $db_conn);

	return $GLOBALS['fixture_timezone_column'];
}

function db_fetch_cell_prepared(string $sql, array $params = [], string $col_name = '', bool $log = true, mixed $db_conn = false) : mixed {
	record('timezone ' . implode(',', $params), $db_conn);

	return '+02:00';
}

function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	$GLOBALS['fixture_queries'][] = [$sql, $params];

	return [];
}

function api_device_count_stream(array $device_ids) : int {
	return count(array_intersect($device_ids, $GLOBALS['fixture_stream_ids']));
}

function upgrade_input_data_1_3_0() : void {
	$GLOBALS['fixture_upgrades'][] = 'upgrade_input_data_1_3_0';
}

\cacti_fixture_source_function($root . '/lib/database.php', 'db_connect_real', __NAMESPACE__);

global $database_sessions, $database_details, $database_persist, $config;

$config            = [];
$database_persist  = false;
$database_sessions = ['default:3306:cacti' => new \stdClass()];

foreach ([true, false] as $timezone_column) {
	$GLOBALS['fixture_calls']           = [];
	$GLOBALS['fixture_timezone_column'] = $timezone_column;

	$connection = db_connect_real('main' . (int) $timezone_column, 'cacti', 'cacti', 'cacti', 'mysql', 3306, 0);
	check($connection instanceof PDO, 'a new connection is opened');

	$calls = array_column($GLOBALS['fixture_calls'], 0);
	$used  = array_column($GLOBALS['fixture_calls'], 1);
	check(count(array_filter($used, fn ($db_conn) => $db_conn !== $connection)) === 0, 'every session query runs on the new connection');
	check(in_array('SET SESSION sql_mode = ? NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES', $calls, true), 'the SQL mode drops the bad modes and adds the required ones');
	check(in_array('SET SESSION time_zone = ? +02:00', $calls, true) === $timezone_column, 'the time zone follows the poller timezone column');
	check(in_array('timezone ' . POLLER_ID, $calls, true) === $timezone_column, 'the time zone is read for this Data Collector');
}

// cmd.php checks the status of Devices without poller items, but never a Stream Device
$GLOBALS['fixture_queries'] = [];
\cacti_fixture_source_block($root . '/cmd.php', __NAMESPACE__, '/^(\$hosts = db_fetch_assoc_prepared\("SELECT h\.id, h\.hostname[^;]*?array_merge\(\[AVAIL_STREAM\], \$params\)\);)/m',
	['sql_where' => 'AND h.poller_id = ?', 'params' => [1]]);
check(str_contains($GLOBALS['fixture_queries'][0][0], 'h.availability_method != ?'), 'cmd.php excludes Stream Devices');
check($GLOBALS['fixture_queries'][0][1] === [AVAIL_STREAM, 1], 'cmd.php binds the Stream availability method first');

// poller.php skips Stream Devices on the main and on a remote Data Collector
foreach (['main' => "IFNULL\\(h\\.disabled,''\\)", 'remote' => "IFNULL\\(h\\.disabled, ''\\)"] as $collector => $disabled) {
	$GLOBALS['fixture_queries'] = [];
	\cacti_fixture_source_block($root . '/poller.php', __NAMESPACE__, '/^\t\t(\$polling_hosts = db_fetch_assoc_prepared\([^;]*?' . $disabled . '[^;]*?\[\$poller_id, AVAIL_STREAM\]\);)/m',
		['sql_where' => '', 'poller_id' => 2]);
	check(str_contains($GLOBALS['fixture_queries'][0][0], 'h.availability_method != ?'), "poller.php excludes Stream Devices on the $collector collector");
	check($GLOBALS['fixture_queries'][0][1] === [2, AVAIL_STREAM], "poller.php binds the Stream availability method on the $collector collector");
}

// Change Device options keeps the Data Collector of Stream Devices
$change_options = '/^\t{3}(\$stream_devices = api_device_count_stream\(\$iarray\);.*?\n\t{3}if \(\$stream_devices > 0 && \$stream_devices < cacti_sizeof\(\$iarray\)\) \{.*?\n\t{3}\})/ms';
$form_array     = ['poller_id' => ['method' => 'drop_sql'], 'description' => ['method' => 'textbox']];

foreach ([[[1, 2], true, true], [[1, 2, 3], false, false], [[], true, false]] as [$stream_ids, $keeps_poller, $notice]) {
	$GLOBALS['fixture_stream_ids'] = $stream_ids;
	$scope                         = \cacti_fixture_source_block($root . '/host.php', __NAMESPACE__, $change_options, ['iarray' => [1, 2, 3], 'form_array' => $form_array]);
	$output                        = ob_get_clean();
	check(isset($scope['form_array']['poller_id']) === $keeps_poller, 'the Data Collector field is offered unless every Device is a Stream Device');
	check(str_contains($output, 'of the selected Devices are Stream Devices') === $notice, 'a mixed selection explains why Stream Devices keep their Data Collector');
}

// the Device edit page only offers the Data Collector a Stream Device already uses
$device_edit = '/^\t(if \(!empty\(\$host\[\'id\'\]\) && \$host\[\'availability_method\'\] == AVAIL_STREAM\) \{.*?\n\t\})/ms';
$fields      = ['poller_id' => ['sql' => 'SELECT id, name FROM poller ORDER BY name', 'description' => 'Choose']];

foreach ([[AVAIL_STREAM, true], [AVAIL_SNMP, false]] as [$availability, $locked]) {
	$scope = \cacti_fixture_source_block($root . '/host.php', __NAMESPACE__, $device_edit,
		['host' => ['id' => 9, 'poller_id' => '4', 'availability_method' => $availability], 'fields_host_edit' => $fields]);
	check(($scope['fields_host_edit']['poller_id']['sql'] === 'SELECT id, name FROM poller WHERE id = 4') === $locked, 'a Stream Device lists only its own Data Collector');
}

// the 1.3.0 upgrade runs the input data cleanup
$GLOBALS['fixture_upgrades'] = [];
\cacti_fixture_source_block($root . '/install/upgrades/1_3_0.php', __NAMESPACE__, '/^\t(upgrade_input_data_1_3_0\(\);)$/m');
check($GLOBALS['fixture_upgrades'] === ['upgrade_input_data_1_3_0'], 'upgrade_to_1_3_0() removes orphaned input data');

print json_encode(['passed' => 'stream-device-support'], JSON_THROW_ON_ERROR) . "\n";
