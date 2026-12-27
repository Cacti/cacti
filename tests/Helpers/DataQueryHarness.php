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
 * Runs the unchanged data query discovery, reindex and poller command code
 * against a disposable MariaDB database named cacti_dq_test. The production
 * functions are loaded into this namespace, so the SNMP, script, automation and
 * remote collector boundaries below stand in for the live services while the
 * real Cacti database helpers and MariaDB transactions do the work.
 *
 * The namespaced POLLER_ID, CACTI_CONNECTION, CACTI_PATH_URL and
 * CACTI_PATH_LIBRARY constants take precedence over the global ones inside
 * this namespace. A fixture process may define them first to run the code as
 * a remote data collector.
 */

namespace Cacti\Test\DataQuery;

$root                      = getenv('CACTI_DQ_SOURCE') ?: dirname(__DIR__, 2);
$GLOBALS['dq_source_root'] = $root;

require_once __DIR__ . '/SourceSlice.php';
require_once __DIR__ . '/FixtureCoverage.php';

if (!defined('HOST_DOWN')) {
	require_once $root . '/include/global_constants.php';
}

if (!function_exists('db_execute_prepared')) {
	foreach (['cacti_sizeof', 'cacti_count', 'cacti_object_hash', 'clean_up_lines', 'array_rekey'] as $function) {
		if (!function_exists($function)) {
			\cacti_fixture_source_function($root . '/lib/functions.php', $function, '');
		}
	}

	require_once $root . '/lib/database.php';
}

// run_data_query(), query_snmp_host() and update_reindex_cache() include these; the fixture stands in for them.
$dq_library = sys_get_temp_dir() . '/cacti-dq-library-' . getmypid();

if (!is_dir($dq_library)) {
	mkdir($dq_library, 0700);
}

foreach (['poller.php', 'api_data_source.php', 'utility.php', 'snmp.php', 'data_query.php'] as $file) {
	file_put_contents($dq_library . '/' . $file, "<?php\n");
}

register_shutdown_function(static function () use ($dq_library) : void {
	foreach (glob($dq_library . '/*.php') ?: [] as $file) {
		unlink($file);
	}

	@rmdir($dq_library);
});

foreach ([
	'POLLER_ID'          => 1,
	'CACTI_CONNECTION'   => 'online',
	'CACTI_PATH_URL'     => '/cacti/',
	'CACTI_PATH_LIBRARY' => $dq_library,
] as $name => $value) {
	if (!defined(__NAMESPACE__ . '\\' . $name)) {
		define(__NAMESPACE__ . '\\' . $name, $value);
	}
}

function load_functions(string $file, array $names) : void {
	$source = file_get_contents($file);

	foreach ($names as $name) {
		if (preg_match('/^function ' . preg_quote($name, '/') . '\(/m', $source)) {
			\cacti_fixture_source_function($file, $name, __NAMESPACE__);
		}
	}
}

load_functions($root . '/lib/snmp.php', ['cacti_snmp_get_from_host']);
load_functions($root . '/lib/data_query.php', [
	'run_data_query', 'query_script_host', 'query_snmp_host', 'data_query_snmp_get_field', 'data_query_snmp_output_format', 'data_query_format_record',
	'data_query_update_host_cache_from_buffer', 'query_check_suitable',
	'get_best_data_query_index_type', 'get_ordered_index_type_list',
	'update_data_query_sort_cache', 'verify_index_order', 'data_query_remap_indexes',
	'data_query_remove_disabled_items', 'rewrite_snmp_enum_value',
	'data_query_local_data', 'data_query_identity_complete',
	'data_query_index', 'data_query_index_lookup', 'data_query_index_exists', 'data_query_cached_indexes',
	'data_query_cache_collations', 'data_query_cache_compare', 'data_query_remote_result',
	'data_query_snmp_walk_empty', 'oid_index_should_strip_trailing_zero_padding',
	'oid_index_strip_trailing_zero_padding', 'data_query_rewrite_indexes',
]);
load_functions($root . '/lib/api_device.php', ['api_device_dq_remove']);
load_functions($root . '/lib/poller.php', ['update_reindex_cache', 'poller_update_poller_reindex_from_buffer']);

$GLOBALS['input_types'] = [];

function record_query(string $query) : bool {
	$GLOBALS['dq_calls']++;

	if (!empty($GLOBALS['dq_capture'])) {
		$GLOBALS['dq_queries'][] = $query;
	}

	if (!empty($GLOBALS['dq_failure']) && preg_match($GLOBALS['dq_failure'], $query)) {
		$GLOBALS['dq_failure_hits']++;

		if ($GLOBALS['dq_failure_hits'] === $GLOBALS['dq_failure_at']) {
			return false;
		}
	}

	return true;
}

function db_fetch_assoc_prepared($query, $params = [], $log = true, $db_conn = false) {
	if (!record_query($query)) {
		return false;
	}

	$rows = \db_fetch_assoc_prepared($query, $params, $log, $db_conn);

	if ($GLOBALS['reverse'] && str_contains($query, 'dl.id AS local_data_id') && is_array($rows)) {
		$rows = array_reverse($rows);
	}

	return $rows;
}

function db_fetch_assoc($query, $log = true, $db_conn = false) {
	if (!record_query($query)) {
		return false;
	}

	return \db_fetch_assoc($query, $log, $db_conn);
}

function db_fetch_row_prepared($query, $params = [], $log = true, $db_conn = false) {
	if (!record_query($query)) {
		return false;
	}

	return \db_fetch_row_prepared($query, $params, $log, $db_conn);
}

function db_fetch_cell_prepared($query, $params = [], $col_name = '', $log = true, $db_conn = false) {
	if (!record_query($query)) {
		return false;
	}

	return \db_fetch_cell_prepared($query, $params, $col_name, $log, $db_conn);
}

function db_execute_prepared($query, $params = [], $log = true, $db_conn = false) {
	if (!record_query($query)) {
		return false;
	}

	$result = \db_execute_prepared($query, $params, $log, $db_conn);

	if (!empty($GLOBALS['dq_pause_after_mark']) && str_contains($query, 'UPDATE host_snmp_cache') && str_contains($query, 'SET present = 0')) {
		fwrite(STDOUT, "marked\n");
		fflush(STDOUT);
		fgets(STDIN);
	}

	return $result;
}

function db_execute($query, $log = true, $db_conn = false) {
	if (!record_query($query)) {
		return false;
	}

	return \db_execute($query, $log, $db_conn);
}

function db_begin_transaction($db_conn = false) {
	if (!empty($GLOBALS['dq_begin_failure'])) {
		return false;
	}

	return \db_begin_transaction($db_conn);
}

function db_commit_transaction($db_conn = false) {
	if (!empty($GLOBALS['dq_commit_failure'])) {
		return false;
	}

	return \db_commit_transaction($db_conn);
}

function db_rollback_transaction($db_conn = false) {
	// A server that already rolled the transaction back makes PDO throw here.
	if (!empty($GLOBALS['dq_rollback_failure'])) {
		throw new \PDOException('There is no active transaction');
	}

	return \db_rollback_transaction($db_conn);
}

function db_column_exists($table, $column, $log = true, $db_conn = false) {
	return true;
}

function sql(string $query, array $params = []) : \PDOStatement {
	$statement = $GLOBALS['db']->prepare($query);
	$statement->execute($params);

	return $statement;
}

function get_data_query_array($id) {
	return $GLOBALS['xml'];
}

function call_remote_data_collector($poller_id, $url, $logtype = 'WEBUI') {
	return $GLOBALS['dq_remote_response'];
}

function get_script_query_path($args, $script_path, $host_id) {
	return $args;
}

function exec_into_array($command_line, &$exit_code = 0) {
	if (!array_key_exists($command_line, $GLOBALS['script'])) {
		throw new \RuntimeException('Unexpected script ' . $command_line);
	}

	$exit_code = $GLOBALS['script_exit'][$command_line] ?? 0;

	return $GLOBALS['script'][$command_line];
}

function read_config_option($name, $force = false) {
	return $name === 'boost_rrd_update_enable' ? 'on' : '';
}

function __esc(...$args) {
	return vsprintf(array_shift($args), $args);
}

function __(...$args) {
	return __esc(...$args);
}

function query_debug_timer_start() {
}

function query_debug_timer_offset($section, $message) {
	return 0.0;
}

function debug_log_insert($type, $text) {
}

function debug_log_insert_section_start($type, $text, $allowcopy = false) {
}

function debug_log_insert_section_end($type) {
}

function cacti_log($string, $output = false, $environ = 'CMDPHP', $level = '') {
	$GLOBALS['dq_logs'][] = $string;
}

function kill_session_var($var) {
	unset($_SESSION[$var]);
}

function update_data_source_title_cache_from_host($host_id, $query_id = 0, $ids = []) {
}

function update_graph_title_cache_from_host($host_id, $query_id = 0, $ids = []) {
}

function automation_execute_data_query($host_id, $snmp_query_id) {
	if (isset($GLOBALS['dq_automation_callback'])) {
		($GLOBALS['dq_automation_callback'])();
	}
}

// Aggregate automation has its own probes; a reindex here only needs the call to resolve.
function automation_reconcile_device_aggregates($host_id) {
}

function api_device_purge_from_remote($device_id, $poller_id = 0) {
	$GLOBALS['dq_purges'][] = $device_id;
}

function api_plugin_hook_function($name, $parm = null) {
	return $parm;
}

function api_data_source_cache_crc_update($poller_id, $variable = 'poller_replicate_data_source_cache_crc') {
}

function poller_push_reindex_only_data_to_main($host_id, $query_id) {
	$GLOBALS['dq_replicated'][] = [$host_id, $query_id];
}

function poller_push_reindex_data_to_poller($host_id = 0, $data_query_id = 0, $force = false) {
}

function poller_item_delete_for_data_source($local_data_ids, $db_conn = false, $log = true) {
	sql('DELETE FROM poller_item WHERE local_data_id IN (' . implode(',', array_map('intval', $local_data_ids)) . ')');
}

function remote_poller_up($poller_id) {
	return !empty($GLOBALS['dq_remote_db']);
}

function poller_push_to_remote_db_connect($device_or_poller_id, $is_poller = false) {
	return $GLOBALS['dq_remote_db'] ?? false;
}

function raise_message($message_id, $message = '', $message_level = 0) {
}

function update_poller_cache_from_query($host_id, $query_id, $local_data_ids) {
	$GLOBALS['poller_updates'][] = $local_data_ids;
}

function push_out_host($host_id, $local_data_id = 0, $data_template_id = 0) {
	$GLOBALS['pushes'][] = [$host_id, $local_data_id, $data_template_id];

	if ($local_data_id) {
		sql('INSERT INTO poller_item (local_data_id, poller_id, rrd_name) VALUES (?,1,?) ON DUPLICATE KEY UPDATE poller_id=1', [$local_data_id, 'fixture']);
	}
}

function microtime($as_float = false) {
	if (!empty($GLOBALS['clock_samples'])) {
		return array_shift($GLOBALS['clock_samples']);
	}

	return \microtime($as_float);
}

// Stands in for the ext-snmp parent class, so sessions report the status of their last request.
class FixtureNativeSnmpSession {
	public $bulk_walk_size;

	public $closed = false;

	public $errno = 0;

	public $error = '';

	public $walk_failed = false;

	public function getErrno() {
		return $this->errno;
	}

	public function getError() {
		return $this->error;
	}
}

function cacti_snmp_session_from_host($host, $bulk_walk_size = 10) {
	if (($GLOBALS['dq_session_failure_size'] ?? null) === $bulk_walk_size) {
		return false;
	}

	if (!empty($GLOBALS['dq_binary_session'])) {
		// Like CactiSnmpBinarySession, it has no ext-snmp parent and cannot report a walk status.
		$session = new class($bulk_walk_size) {
			public $bulk_walk_size;

			public $closed = false;

			public function __construct($size) {
				$this->bulk_walk_size = $size;
			}

			public function close() {
				$this->closed = true;
			}

			public function getErrno() {
				return 0;
			}

			public function getError() {
				return '';
			}
		};
	} else {
		$session = new class($bulk_walk_size) extends FixtureNativeSnmpSession {
			public function __construct($size) {
				$this->bulk_walk_size = $size;
			}

			public function close() {
				$this->closed = true;
			}
		};
	}

	$GLOBALS['dq_sessions'][] = $session;

	return $session;
}

function cacti_snmp_session_walk($session, $oid, $dummy = false, $max_repetitions = null, $non_repeaters = null, $value_output_format = 1) {
	$GLOBALS['walks'][] = ['oid' => $oid, 'size' => $session->bulk_walk_size];

	if ($session instanceof FixtureNativeSnmpSession) {
		[$session->errno, $session->error] = $GLOBALS['dq_walk_status'];

		// Like cacti_snmp_session_walk(), record a walk that failed with only a warning.
		$session->walk_failed = $GLOBALS['dq_walk_status'][2] ?? false;
	}

	if (isset($GLOBALS['benchmark_walks'])) {
		return $GLOBALS['benchmark_walks'][$oid];
	}

	if ($oid === '.1.2.1') {
		if ($session->bulk_walk_size === 5 && $GLOBALS['fail_second_walk']) {
			return [];
		}

		return ['.1.2.1.1' => '1', '.1.2.1.2' => '2'];
	}

	if ($oid === '.1.2.2') {
		return ['.1.2.2.1' => 'port1', '.1.2.2.2' => 'port2'];
	}

	throw new \RuntimeException('Unexpected walk ' . $oid);
}

function cacti_snmp_session_get($session, $oid, $strip_alpha = false) {
	$GLOBALS['dq_gets'][] = $oid;

	// a successful get replaces the status left by the preceding walk
	if ($session instanceof FixtureNativeSnmpSession) {
		$session->errno = 0;
		$session->error = '';
	}

	return $GLOBALS['dq_get_values'][$oid] ?? '2';
}

// lib/snmp.php defines these; it is not loaded, so the GET paths that choose an output format resolve them here.
const SNMP_STRING_OUTPUT_GUESS = 1;
const SNMP_STRING_OUTPUT_ASCII = 2;
const SNMP_STRING_OUTPUT_HEX   = 3;

// Records the arguments of a walk-method field, which walks without a session.
function cacti_snmp_walk(...$args) {
	$GLOBALS['dq_walk_args'][] = $args;

	return [];
}

// Like the real cacti_snmp_get(), a failed request returns 'U'.
function cacti_snmp_get(...$args) {
	$GLOBALS['dq_gets'][]     = $args[2];
	$GLOBALS['dq_get_args'][] = $args;

	return $GLOBALS['dq_get_values'][$args[2]] ?? '2';
}

function connect_fixture() : void {
	global $database_sessions, $database_default, $database_hostname, $database_port;

	$database_default = getenv('CACTI_DQ_DB_NAME') ?: 'cacti_dq_test';

	if (!preg_match('/^cacti_dq_test(?:_[a-z0-9]+)?$/D', $database_default)) {
		throw new \RuntimeException('Use a disposable cacti_dq_test database');
	}

	$database_hostname = getenv('CACTI_DQ_DB_HOST') ?: '127.0.0.1';
	$database_port     = getenv('CACTI_DQ_DB_PORT') ?: '3306';
	$GLOBALS['db']     = new \PDO("mysql:host=$database_hostname;port=$database_port;dbname=$database_default;charset=utf8mb4",
		getenv('CACTI_DQ_DB_USER') ?: 'root', getenv('CACTI_DQ_DB_PASSWORD') ?: '',
		[\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);

	$database_sessions["$database_hostname:$database_port:$database_default"] = $GLOBALS['db'];
}

function reset_fixture(int $count = 2) : void {
	$root = $GLOBALS['dq_source_root'];

	connect_fixture();

	$schema = file_get_contents($root . '/cacti.sql');
	$tables = ['host', 'sites', 'host_snmp_query', 'data_input', 'snmp_query', 'data_local',
		'data_template_data', 'data_input_fields', 'data_input_data', 'host_snmp_cache',
		'poller_reindex', 'poller_item', 'poller_output_boost', 'graph_templates_item',
		'data_template_rrd', 'graph_local', 'poller_command', 'poller'];

	// Rebuild once per process, so a database left by another branch cannot supply a stale schema.
	static $rebuilt = false;

	foreach ($tables as $table) {
		if (!preg_match('/CREATE TABLE `?' . $table . '`? \(.*?;\n/s', $schema, $match)) {
			throw new \RuntimeException('Missing production schema for ' . $table);
		}

		if (!$rebuilt) {
			$GLOBALS['db']->exec('DROP TABLE IF EXISTS ' . $table);
		}

		$GLOBALS['db']->exec(str_replace('CREATE TABLE ', 'CREATE TABLE IF NOT EXISTS ', $match[0]));
		$GLOBALS['db']->exec('TRUNCATE TABLE ' . $table);
	}

	$rebuilt = true;

	sql("INSERT INTO host (id,status,disabled,poller_id,hostname,snmp_version,bulk_walk_size) VALUES (1,3,'',1,'fixture.invalid',2,10)");
	sql("INSERT INTO host_snmp_query (host_id,snmp_query_id,sort_field,reindex_method) VALUES (1,1,'ifName',0)");
	sql('INSERT INTO data_input (id,type_id) VALUES (1,4)');
	sql('INSERT INTO snmp_query (id,data_input_id) VALUES (1,1)');
	sql("INSERT INTO data_input_fields (id,data_input_id,data_name) VALUES (1,1,'index_value'),(2,1,'index_type')");

	$GLOBALS['xml'] = ['script_path' => 'fixture', 'arg_index' => 'index', 'arg_num_indexes' => 'count', 'arg_query' => 'query', 'output_delimiter' => '!', 'index_order' => 'ifName:ifDescr', 'index_order_type' => 'alphanumeric', 'fields' => [
		'ifName'  => ['direction' => 'input', 'query_name' => 'ifName'],
		'ifDescr' => ['direction' => 'input', 'query_name' => 'ifDescr'],
	]];

	$GLOBALS['script']      = ['index' => [], 'count' => [(string) $count], 'query ifName' => [], 'query ifDescr' => []];
	$GLOBALS['script_exit'] = [];

	$GLOBALS['pushes']           = $GLOBALS['poller_updates']   = $GLOBALS['dq_logs'] = $GLOBALS['dq_queries'] = $GLOBALS['dq_replicated'] = [];
	$GLOBALS['dq_begin_failure'] = $GLOBALS['dq_commit_failure'] = $GLOBALS['dq_rollback_failure'] = $GLOBALS['reverse'] = false;

	$GLOBALS['dq_failure']                       = null;
	$GLOBALS['dq_failure_hits']                  = 0;
	$GLOBALS['dq_failure_at']                    = 1;
	$GLOBALS['dq_capture']                       = false;
	$GLOBALS['dq_remote_response']               = '';
	$GLOBALS['data_query_rewrite_indexes_cache'] = [];
	$GLOBALS['data_query_xml_arrays']            = [];
	$GLOBALS['clock_samples']                    = [];
	$GLOBALS['walks']                            = [];
	$GLOBALS['fail_second_walk']                 = false;
	$GLOBALS['dq_sessions']                      = $GLOBALS['dq_purges'] = [];
	$GLOBALS['dq_gets']                          = [];
	$GLOBALS['dq_get_values']                    = [];
	$GLOBALS['dq_walk_status']                   = [0, ''];
	$GLOBALS['dq_binary_session']                = false;

	unset($GLOBALS['dq_session_failure_size'], $GLOBALS['dq_automation_callback'], $GLOBALS['benchmark_walks'], $GLOBALS['dq_remote_db']);

	$inserts = [
		'data_local (id,host_id,snmp_query_id,snmp_index,orphan,data_template_id)'                => [],
		'data_template_data (id,local_data_id,data_input_id)'                                     => [],
		'data_input_data (data_template_data_id,data_input_field_id,value)'                       => [],
		'poller_item (local_data_id,poller_id,rrd_name)'                                          => [],
		'host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present)'   => [],
	];

	foreach (array_chunk(range(1, max(1, $count)), 1000) as $chunk) {
		foreach ($chunk as $i) {
			if ($count === 0) {
				break;
			}

			$inserts['data_local (id,host_id,snmp_query_id,snmp_index,orphan,data_template_id)'][] = "($i,1,1,'$i',0,1)";
			$inserts['data_template_data (id,local_data_id,data_input_id)'][]                      = "($i,$i,1)";
			$inserts['data_input_data (data_template_data_id,data_input_field_id,value)'][]        = "($i,1,'port$i'),($i,2,'ifName')";
			$inserts['poller_item (local_data_id,poller_id,rrd_name)'][]                           = "($i,1,'fixture')";

			foreach (['ifName' => 'port', 'ifDescr' => 'description'] as $field => $prefix) {
				$inserts['host_snmp_cache (host_id,snmp_query_id,field_name,field_value,snmp_index,oid,present)'][] = "(1,1,'$field','$prefix$i','$i','',1)";
				$GLOBALS['script']['query ' . $field][]                                                             = $i . '!' . $prefix . $i;
			}

			$GLOBALS['script']['index'][] = (string) $i;
		}

		foreach ($inserts as $table => $rows) {
			if ($rows) {
				sql('INSERT INTO ' . $table . ' VALUES ' . implode(',', $rows));
			}

			$inserts[$table] = [];
		}
	}

	// A production cache carries index statistics; a freshly bulk-loaded table has none until
	// InnoDB samples it, so the optimizer would plan the identity lookups against an empty table.
	sql('ANALYZE TABLE host_snmp_cache')->fetchAll();

	$GLOBALS['dq_calls'] = $GLOBALS['database_total_queries'] = 0;
}

/**
 * Runs the unchanged per-device worker loop of poller_commands.php against the
 * queued poller_command rows.
 *
 * @param float|null $started The worker start time used for its deadline.
 */
function worker_fixture(?float $started = null) : void {
	$source = file_get_contents($GLOBALS['dq_source_root'] . '/poller_commands.php');
	$offset = strpos($source, "\t\$poller_commands = db_fetch_assoc_prepared(", strpos($source, 'Register the child process'));
	$end    = $offset === false ? false : strpos($source, "\n\tunregister_process('commands', 'child'", $offset);

	if ($offset === false || $end === false) {
		throw new \RuntimeException('Cannot locate command worker');
	}

	$temporary = tempnam(sys_get_temp_dir(), 'cacti-query-worker-');
	$line      = substr_count(substr($source, 0, $offset), "\n");

	file_put_contents($temporary, '<?php namespace ' . __NAMESPACE__ . ';' . str_repeat("\n", $line) . substr($source, $offset, $end - $offset));
	$GLOBALS['cacti_fixture_source_map'][$temporary] = realpath($GLOBALS['dq_source_root'] . '/poller_commands.php');

	$poller_id        = $host_id = 1;
	$last_host_id     = $verbosity = 0;
	$first_host       = true;
	$max_updated      = 2000000000;
	$poller_db_cnn_id = $GLOBALS['db'];
	$start            = $started ?? \microtime(true);

	if (!defined('MAX_RECACHE_RUNTIME')) {
		define('MAX_RECACHE_RUNTIME', 600);
	}

	try {
		require $temporary;
	} finally {
		unlink($temporary);
	}
}

/*
 * The production cacti_snmp_session_walk(), loaded on its own so a test can
 * check the walk status it records for data_query_snmp_walk_empty(). Only the
 * ext-snmp call and its logging are replaced.
 */

namespace Cacti\Test\DataQuery\SnmpWalk;

const SNMP_STRING_OUTPUT_GUESS = 1;

function cacti_snmp_session_call($session, $method, $args, &$warning, $fallback_handler = null) {
	$warning = $GLOBALS['dq_walk_warning'];

	return $GLOBALS['dq_walk_result'];
}

function cacti_snmp_log_session_error($session, $info, $oid, $warning = '') {
	$GLOBALS['dq_walk_errors'][] = $warning;
}

function format_snmp_string($string, $snmp_oid_included = false, $value_output_format = SNMP_STRING_OUTPUT_GUESS, $strip_alpha = false) {
	return $string;
}

\cacti_fixture_source_function($GLOBALS['dq_source_root'] . '/lib/snmp.php', 'cacti_snmp_session_walk', __NAMESPACE__);
