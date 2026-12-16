<?php
// Copyright (C) 2004-2026 The Cacti Group. GPL-2.0-or-later.

namespace Cacti\Test\StreamDeviceSupport;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';

/*
 * PR #9351: a Stream Device is fed by a Stream receiver, so cmd.php and
 * poller.php skip it, the Device pages and Change Device options keep its
 * Data Collector, and DSStats still reads its data sources.  db_connect_real()
 * applies its session settings to the connection it opens, the Data Input
 * Methods page hides the Stream data input methods, and the 1.2.32 upgrade
 * removes input data no data source can use.  The checked-in code runs with
 * its original line numbers against an in-memory SQLite database.
 */

$root = realpath(dirname(__DIR__, 3));

require $root . '/include/global_constants.php';

if (!defined('SQL_NO_CACHE')) {
	define('SQL_NO_CACHE', '');
}

$config = array('poller_id' => 1);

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

function fixture_db() : \PDO {
	return $GLOBALS['fixture_db'];
}

// MySQL accepts "" as an empty string, SQLite only ''
function fixture_query(string $sql, array $params = array()) : \PDOStatement {
	$query = fixture_db()->prepare(str_replace('""', "''", $sql));
	$query->execute(array_values($params));

	return $query;
}

// db_connect_real() resolves PDO in this namespace, so no database server is needed
class PDO {
	public const ATTR_PERSISTENT               = \PDO::ATTR_PERSISTENT;
	public const ATTR_TIMEOUT                  = \PDO::ATTR_TIMEOUT;
	public const ATTR_ERRMODE                  = \PDO::ATTR_ERRMODE;
	public const ERRMODE_EXCEPTION             = \PDO::ERRMODE_EXCEPTION;
	public const ERRMODE_SILENT                = \PDO::ERRMODE_SILENT;
	public const MYSQL_ATTR_FOUND_ROWS         = 1005;
	public const MYSQL_ATTR_MULTI_STATEMENTS   = 1013;
	public const MYSQL_ATTR_SSL_CA             = 1009;
	public const MYSQL_ATTR_SSL_KEY            = 1007;
	public const MYSQL_ATTR_SSL_CERT           = 1008;

	public function __construct(public string $dsn, mixed ...$args) {
	}

	public function setAttribute(int $attribute, mixed $value) : bool {
		return true;
	}
}

function cacti_object_hash(object $object) : string {
	return spl_object_hash($object);
}

function db_get_global_variable(string $variable, mixed $db_conn = false) : mixed {
	return '10.11.6-MariaDB';
}

function record(string $call, mixed $db_conn) : void {
	$GLOBALS['fixture_calls'][] = array($call, $db_conn);
}

function db_fetch_cell(string $sql, string $col_name = '', bool $log = true, mixed $db_conn = false) : mixed {
	// db_connect_real() asks the connection it opened whether the poller has a timezone column
	if ($db_conn instanceof PDO && str_starts_with($sql, 'SHOW COLUMNS FROM `poller`')) {
		record('column poller.timezone', $db_conn);

		return $GLOBALS['fixture_timezone_column'] ? 'timezone' : false;
	}

	if ($db_conn instanceof PDO) {
		record('sql_mode', $db_conn);

		return 'STRICT_TRANS_TABLES,NO_ZERO_DATE';
	}

	return fixture_query($sql)->fetchColumn();
}

function db_fetch_cell_prepared(string $sql, array $params = array(), string $col_name = '', bool $log = true, mixed $db_conn = false) : mixed {
	if ($db_conn instanceof PDO) {
		record('timezone ' . implode(',', $params), $db_conn);

		return '+02:00';
	}

	return fixture_query($sql, $params)->fetchColumn();
}

function db_execute_prepared(string $sql, array $params = array(), bool $log = true, mixed $db_conn = false) : bool {
	if ($db_conn instanceof PDO) {
		record($sql . ' ' . implode(',', $params), $db_conn);

		return true;
	}

	fixture_query($sql, $params);

	return true;
}

function db_column_exists(string $table, string $column, bool $log = true, mixed $db_conn = false) : bool {
	record("column $table.$column", $db_conn);

	return $GLOBALS['fixture_timezone_column'];
}

function db_fetch_assoc_prepared(string $sql, array $params = array(), bool $log = true, mixed $db_conn = false) : array {
	return fixture_query($sql, $params)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_fetch_assoc(string $sql, bool $log = true, mixed $db_conn = false) : array {
	return fixture_query($sql)->fetchAll(\PDO::FETCH_ASSOC);
}

function db_table_exists(string $table) : bool {
	return fixture_query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?", array($table))->fetchColumn() > 0;
}

function db_install_execute(string $sql, array $params = array(), bool $log = true, mixed $db_conn = false) : bool {
	$GLOBALS['fixture_installs'][] = $sql;
	fixture_query($sql, $params);

	return true;
}

function get_nfilter_request_var(string $name, mixed $default = '') : mixed {
	return $GLOBALS['fixture_request'][$name] ?? $default;
}

function api_device_purge_from_remote($device_id, $poller_id) : void {
	$GLOBALS['fixture_remote'][] = array('purge', $device_id, $poller_id);
}

function api_device_replicate_out($device_id, $poller_id) : void {
	$GLOBALS['fixture_remote'][] = array('replicate', $device_id, $poller_id);
}

function api_device_update_host_template($device_id, $host_template_id) : void {
}

function push_out_host($host_id) : void {
}

function raise_message($message_id, $message = '', $message_level = 0) : void {
	$GLOBALS['fixture_messages'][$message_id] = $message;
}

function api_device_change_field_match($field_name) : bool {
	return true;
}

function read_config_option($name) : string {
	return '';
}

function form_selectable_cell($contents, $id, $width = '', $style_or_class = '', $title = '') : void {
	$GLOBALS['fixture_cells'][] = (string) $contents;
}

$db = new \PDO('sqlite::memory:');
$db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
$GLOBALS['fixture_db'] = $db;

$db->exec('CREATE TABLE host (id INTEGER PRIMARY KEY, description TEXT, hostname TEXT, poller_id INTEGER, disabled TEXT, deleted TEXT,
	availability_method INTEGER, ping_port INTEGER, ping_method INTEGER, ping_retries INTEGER, ping_timeout INTEGER)');
$db->exec('CREATE TABLE poller_item (local_data_id INTEGER, host_id INTEGER)');
$db->exec('CREATE TABLE data_input (id INTEGER PRIMARY KEY, name TEXT, hash TEXT, type_id INTEGER)');
$db->exec('CREATE TABLE data_input_fields (id INTEGER PRIMARY KEY, data_input_id INTEGER)');
$db->exec('CREATE TABLE data_template_data (id INTEGER PRIMARY KEY, local_data_id INTEGER, data_input_id INTEGER, data_source_path TEXT, rrd_num INTEGER)');
$db->exec('CREATE TABLE data_input_data (data_input_field_id INTEGER, data_template_data_id INTEGER)');
$db->exec('CREATE TABLE poller_command (poller_id INTEGER, time TEXT, action INTEGER, command TEXT)');

// 7 and 9 are Stream Devices, 8 is polled over SNMP, 10 is SNMP without poller items
$insert = $db->prepare("INSERT INTO host (id, description, hostname, poller_id, disabled, deleted, availability_method, ping_port, ping_method, ping_retries, ping_timeout)
	VALUES (?, ?, ?, 1, '', '', ?, 23, 1, 1, 400)");

foreach (array(7 => AVAIL_STREAM, 8 => AVAIL_SNMP, 9 => AVAIL_STREAM, 10 => AVAIL_PING) as $id => $availability) {
	$insert->execute(array($id, "Device $id", "device$id.example", $availability));
}

$db->exec('INSERT INTO poller_item (local_data_id, host_id) VALUES (1, 8)');

\cacti_fixture_source_function($root . '/lib/database.php', 'db_in_params', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/database.php', 'db_current_connection', __NAMESPACE__);
\cacti_fixture_source_function($root . '/lib/database.php', 'db_connect_real', __NAMESPACE__);

foreach (array('api_device_is_stream', 'api_device_count_stream', 'api_device_change_snmpv3_valid', 'api_device_change_options') as $function) {
	\cacti_fixture_source_function($root . '/lib/api_device.php', $function, __NAMESPACE__);
}

\cacti_fixture_source_function($root . '/lib/dsstats.php', 'get_rrdfile_names', __NAMESPACE__);
\cacti_fixture_source_function($root . '/install/upgrades/1_2_32.php', 'upgrade_1_2_32_input_data', __NAMESPACE__);

// db_connect_real() applies the session settings to the connection it opens
global $database_sessions, $database_details, $database_persist;

$database_persist  = false;
$database_sessions = array('default:3306:cacti' => new \stdClass());

foreach (array(true, false) as $timezone_column) {
	$GLOBALS['fixture_calls']           = array();
	$GLOBALS['fixture_timezone_column'] = $timezone_column;

	$connection = db_connect_real('main' . (int) $timezone_column, 'cacti', 'cacti', 'cacti', 'mysql', 3306, 0);
	check($connection instanceof PDO, 'a new connection is opened');

	$calls = array_column($GLOBALS['fixture_calls'], 0);
	$used  = array_column($GLOBALS['fixture_calls'], 1);
	check(count(array_filter($used, fn ($db_conn) => $db_conn !== $connection)) === 0, 'every session query runs on the new connection');
	check(in_array('SET SESSION sql_mode = ? NO_ENGINE_SUBSTITUTION,ALLOW_INVALID_DATES', $calls, true), 'the SQL mode drops the bad modes and adds the required ones');
	check(in_array('SET SESSION time_zone = ? +02:00', $calls, true) === $timezone_column, 'the time zone follows the poller timezone column');
	check(in_array('timezone 1', $calls, true) === $timezone_column, 'the time zone is read for this Data Collector');
}

// cmd.php checks the status of Devices without poller items, but never a Stream Device
$scope = \cacti_fixture_source_block($root . '/cmd.php', __NAMESPACE__, '/^(\$hosts = db_fetch_assoc_prepared\("SELECT h\.id, h\.hostname[^;]*?array_merge\(array\(AVAIL_STREAM\), \$params\)\);)/m',
	array('sql_where' => 'AND h.poller_id = ?', 'params' => array(1)));
check(array_column($scope['hosts'], 'id') === array(10), 'cmd.php only checks the up/down status of Devices that are not Stream Devices');

// poller.php skips Stream Devices on the main and on a remote Data Collector
$polling = array(
	'main'   => '/if \(\$poller_id == \'1\'\) \{\n\t\t(\$polling_hosts = db_fetch_assoc_prepared\([^;]*?array\(\$poller_id, AVAIL_STREAM\)\);)/',
	'remote' => '/\t\} else \{\n\t\t(\$polling_hosts = db_fetch_assoc_prepared\([^;]*?array\(\$poller_id, AVAIL_STREAM\)\);)/',
);

foreach ($polling as $collector => $pattern) {
	$scope = \cacti_fixture_source_block($root . '/poller.php', __NAMESPACE__, $pattern, array('poller_id' => 1));
	check(array_column($scope['polling_hosts'], 'id') === array(8, 10), "poller.php does not poll Stream Devices on the $collector Data Collector");
}

// Change Device options keeps the Data Collector of Stream Devices
$change_options = '/^\t{3}(\$stream_devices = api_device_count_stream\(\$host_array\);.*?\n\t{3}if \(\$stream_devices > 0 && \$stream_devices == cacti_sizeof\(\$host_array\)\) \{.*?\n\t{3}\})/ms';
$form_fields    = array('poller_id' => array('method' => 'drop_sql'), 'description' => array('method' => 'textbox'));

foreach (array(array(array(7, 8), true, true), array(array(7, 9), false, false), array(array(8, 10), true, false)) as [$host_array, $keeps_poller, $notice]) {
	ob_start();
	$scope  = \cacti_fixture_source_block($root . '/host.php', __NAMESPACE__, $change_options, array('host_array' => $host_array, 'fields_host_edit' => $form_fields));
	$output = ob_get_clean();
	check(isset($scope['form_array']['poller_id']) === $keeps_poller, 'the Data Collector field is offered unless every Device is a Stream Device');
	check(str_contains($output, '1 of the selected Devices are Stream Devices') === $notice, 'a mixed selection explains why Stream Devices keep their Data Collector');
}

// the Device edit page only offers the Data Collector a Stream Device already uses
$device_edit = '/^\t(if \(!empty\(\$host\[\'id\'\]\) && \$host\[\'availability_method\'\] == AVAIL_STREAM\) \{.*?\n\t\})/ms';
$edit_fields = array('poller_id' => array('sql' => 'SELECT id, name FROM poller ORDER BY name', 'description' => 'Choose'));

foreach (array(array(AVAIL_STREAM, true), array(AVAIL_SNMP, false)) as [$availability, $locked]) {
	$scope = \cacti_fixture_source_block($root . '/host.php', __NAMESPACE__, $device_edit,
		array('host' => array('id' => 9, 'poller_id' => '4', 'availability_method' => $availability), 'fields_host_edit' => $edit_fields));
	check(($scope['fields_host_edit']['poller_id']['sql'] === 'SELECT id, name FROM poller WHERE id = 4') === $locked, 'a Stream Device lists only its own Data Collector');
}

// the Device list has no polling statistics for a Stream Device
$device_row = '/^\t{3}(if \(\$host\[\'availability_method\'\] != AVAIL_STREAM\) \{.*?\n\t{3}\}$)/ms';
$statistics = array('polling_time' => 1.234, 'cur_time' => 2.345, 'avg_time' => 3.456, 'availability' => 99.5);

foreach (array(AVAIL_STREAM => array('N/A', 'N/A', 'N/A', 'N/A', 'N/A'), AVAIL_SNMP => array('5 days', '1.23', '2.35', '3.46', '99.5 %')) as $availability => $cells) {
	$GLOBALS['fixture_cells'] = array();
	\cacti_fixture_source_block($root . '/host.php', __NAMESPACE__, $device_row,
		array('host' => array('id' => 7, 'availability_method' => $availability) + $statistics, 'uptime' => '5 days'));
	check($GLOBALS['fixture_cells'] === $cells, 'the Device list shows polling statistics only for polled Devices');
}

// Change Device options moves other Devices, but a Stream Device keeps its Data Collector
global $fields_host_edit;

$fields_host_edit                  = array('description' => array(), 'poller_id' => array());
$GLOBALS['fixture_request']        = array('description' => 'Renamed', 'poller_id' => 2);
$GLOBALS['fixture_remote']         = array();
$GLOBALS['fixture_messages']       = array();
api_device_change_options(array(7, 8), array('t_description' => 'on', 't_poller_id' => 'on'));
check(fixture_query('SELECT id, description, poller_id FROM host WHERE id IN (7, 8) ORDER BY id')->fetchAll(\PDO::FETCH_NUM) === array(array(7, 'Renamed', 1), array(8, 'Renamed', 2)),
	'Change Device options keeps the Data Collector of a Stream Device and updates the other fields');
check($GLOBALS['fixture_remote'] === array(array('replicate', 8, 2)), 'only the polled Device is replicated to its new Data Collector');
check(str_starts_with($GLOBALS['fixture_messages']['stream_poller_kept'] ?? '', '1 Stream Device(s) kept their Data Collector'), 'Change Device options reports the Stream Devices it kept');

$GLOBALS['fixture_messages'] = array();
api_device_change_options(array(10), array('t_description' => 'on'));
check(!isset($GLOBALS['fixture_messages']['stream_poller_kept']) && !api_device_is_stream(10) && api_device_is_stream(9), 'only Stream Devices are reported as kept');

// the Data Input Methods page hides the Stream data input methods with the other system ones
$scope = \cacti_fixture_source_block($root . '/include/global_arrays.php', __NAMESPACE__, '/^(\$hash_system_data_inputs = array\(.*?\n\);)/ms');
$GLOBALS['hash_system_data_inputs'] = $scope['hash_system_data_inputs'];
$scope = \cacti_fixture_source_block($root . '/data_input.php', __NAMESPACE__, '/^\t(global \$input_types, \$di_actions, \$item_rows, \$hash_system_data_inputs;)$/m');
$scope = \cacti_fixture_source_block($root . '/data_input.php', __NAMESPACE__, '/^\t(\$sql_where \.= \(\$sql_where != \'\' \? \' AND\' : \'WHERE\'\) \. " \(di\.hash NOT IN[^;]*;)/m',
	array('sql_where' => '', 'hash_system_data_inputs' => $scope['hash_system_data_inputs']));

$data_inputs = $db->prepare('INSERT INTO data_input (id, name, hash, type_id) VALUES (?, ?, ?, ?)');

foreach (array(array(1, 'Get SNMP Data', '3eb92bb845b9660a7445cf9740726522', 2), array(2, 'Get Stream Data', '7ed649bfa9cd627d7482b7700e88db53', DATA_INPUT_TYPE_STREAM),
	array(3, 'Get Stream Data (Indexed)', '8489967af7ec4addacc6a67ca4e36c16', DATA_INPUT_TYPE_STREAM_QUERY), array(4, 'Unix - Ping Host', 'cc948e4de13f32b6aea45abaadd287a3', 1)) as $row) {
	$data_inputs->execute($row);
}

check(fixture_query('SELECT name FROM data_input AS di ' . $scope['sql_where'])->fetchAll(\PDO::FETCH_COLUMN) === array('Unix - Ping Host'), 'the Data Input Methods page hides the Stream data input methods');

// DSStats reads Stream data sources, which never have poller items
$db->exec("INSERT INTO data_template_data (id, local_data_id, data_input_id, data_source_path, rrd_num) VALUES
	(1, 0, 1, '', 1), (2, 21, 1, '<path_rra>/21.rrd', 1), (3, 22, 2, '<path_rra>/22.rrd', 2), (4, 23, 3, '<path_rra>/23.rrd', 1), (5, 24, 4, '<path_rra>/24.rrd', 1)");
$db->exec('INSERT INTO poller_item (local_data_id, host_id) VALUES (21, 8)');

check(array_column(get_rrdfile_names(), 'local_data_id') === array(21, 22, 23), 'DSStats reads polled and Stream data sources only');
$threads = array(get_rrdfile_names(1, 2), get_rrdfile_names(2, 2));
check(array_merge(...array_map(fn ($rows) => array_column($rows, 'local_data_id'), $threads)) === array(21, 22, 23), 'DSStats threads share the polled and Stream data sources');

// the 1.2.32 upgrade runs the input data cleanup, which keeps only input data a data source can use
$db->exec('INSERT INTO data_input_fields (id, data_input_id) VALUES (11, 1), (12, 2)');
$db->exec('INSERT INTO data_input_data (data_input_field_id, data_template_data_id) VALUES (11, 2), (12, 3), (11, 3), (12, 99)');
$GLOBALS['fixture_installs'] = array();
\cacti_fixture_source_block($root . '/install/upgrades/1_2_32.php', __NAMESPACE__, '/^\t(upgrade_1_2_32_input_data\(\);)$/m');
check(fixture_query('SELECT data_input_field_id, data_template_data_id FROM data_input_data ORDER BY 1, 2')->fetchAll(\PDO::FETCH_NUM) === array(array(11, 2), array(12, 3)),
	'upgrade_to_1_2_32() removes input data that does not belong to the data template input method');

$GLOBALS['fixture_db']       = new \PDO('sqlite::memory:');
$GLOBALS['fixture_installs'] = array();
upgrade_1_2_32_input_data();
check($GLOBALS['fixture_installs'] === array(), 'the input data cleanup leaves a schema without its tables alone');

print json_encode(array('passed' => 'stream-device-support'), JSON_THROW_ON_ERROR) . "\n";