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
 | http://www.cacti.net/                                                   |
 +-------------------------------------------------------------------------+
*/

/*
 * Bootstrap for the Audit Log behaviour suite (tests/phpunit-audit-log.xml).
 *
 * lib/audit.php is exercised against stand-ins for the Cacti db_*,
 * request-variable, settings and logging functions, which record each call in
 * $GLOBALS['__test_db_calls'] and hand back either a queued fixture (see
 * audit_test_mock_db() below) or a safe default.  Nothing here talks to a
 * database or a network.
 *
 * The stand-ins replace core functions, so this suite never shares a process
 * with the Unit suite: it lives under tests/fixtures, which the Unit suite
 * does not collect, and tests/Unit/Audit/AuditBehaviourSuiteTest.php runs it
 * in a child process.
 */

$cacti_root = dirname(__DIR__, 3);

// The changed-line coverage gates run this suite with CACTI_PR_RAW_COVERAGE
// set (tests/tools/request_coverage.d/audit-log.sh), so lib/audit*.php are
// credited before they load.
require_once $cacti_root . '/tests/Helpers/RequestCoverage.php';
require_once $cacti_root . '/include/vendor/autoload.php';

$GLOBALS['config'] = [
	'base_path'       => $cacti_root,
	'url_path'        => '/cacti/',
	'cacti_version'   => trim((string) file_get_contents($cacti_root . '/include/cacti_version')),
	'cacti_server_os' => 'unix',
];

$GLOBALS['__test_db_calls']    = [];
$GLOBALS['__test_db_fixtures'] = [];
$GLOBALS['__test_processes']   = ['registered' => [], 'results' => [true], 'now' => 1000.0, 'paused' => []];

/**
 * Queues a canned return value for the next matching call to a stubbed
 * db_* function, so a test can control exactly what an Audit function
 * reads back without redeclaring the global db_* stub itself.
 *
 * @param string          $fn     Stubbed function name, e.g. 'db_fetch_row_prepared'.
 * @param string|callable $match  Substring the SQL must contain, or a callable(string $sql, array $params): bool.
 * @param mixed           $result Value to hand back when matched.
 *
 * @return void
 */
function audit_test_mock_db($fn, $match, $result) {
	$GLOBALS['__test_db_fixtures'][$fn][] = ['match' => $match, 'result' => $result];
}

/**
 * Clears queued db_* fixtures, the call log, and stubbed config options.
 * Safe to call between tests.
 *
 * @return void
 */
function audit_test_reset_db_mocks() {
	$GLOBALS['__test_db_fixtures']       = [];
	$GLOBALS['__test_db_calls']          = [];
	$GLOBALS['__test_config_options']    = [];
	$GLOBALS['__test_db_affected_rows']  = 0;
	$GLOBALS['__test_logs']              = [];
	$GLOBALS['__test_processes']         = ['registered' => [], 'results' => [true], 'now' => 1000.0, 'paused' => []];

	unset($GLOBALS['audit_log_table_available'], $GLOBALS['audit_event_schema_ready']);
	unset($GLOBALS['audit_task_registry_ensure'], $GLOBALS['audit_task_registry_hostname'], $GLOBALS['audit_task_registry_converted'], $GLOBALS['audit_task_lock_clock'], $GLOBALS['audit_task_lock_rows']);
}

/**
 * Stands in for a host-aware, cluster-safe process registry and puts
 * audit_task_lock() on a fake clock that advances by each pause. The winning
 * insert reports row id 41.
 *
 * @param array $results Answers of successive register_process() calls; the
 *                       last repeats. A callable answer is invoked.
 *
 * @return void
 */
function audit_test_task_registry(array $results = [true]): void {
	$GLOBALS['__test_processes']['results']    = $results;
	$GLOBALS['audit_task_registry_ensure']     = fn () => true;
	$GLOBALS['audit_task_registry_hostname']   = fn () => 'poller-a';
	$GLOBALS['audit_task_lock_clock']          = function (int $usec): float {
		if ($usec > 0) {
			$GLOBALS['__test_processes']['paused'][] = $usec;
		}

		return $GLOBALS['__test_processes']['now'] += $usec / 1000000;
	};

	audit_test_mock_db('db_fetch_insert_id', '', 41);
}

/**
 * Parameters of each audit_task_unlock() release issued so far.
 *
 * @return array<int, array>
 */
function audit_test_task_releases(): array {
	$releases = [];

	foreach ($GLOBALS['__test_db_calls'] as $call) {
		if (str_starts_with($call['sql'], 'DELETE FROM processes') && str_contains($call['sql'], 'WHERE id = ?') && !str_contains($call['sql'], 'timeout')) {
			$releases[] = $call['params'];
		}
	}

	return $releases;
}

/**
 * Records a stubbed db_* call and resolves it against any queued fixtures.
 * Most-recently-registered fixture wins, so a test can override an earlier
 * default without it winning by being checked first.
 *
 * @param string $fn      Stubbed function name.
 * @param string $sql     SQL text passed to the stub.
 * @param array  $params  Bind parameters passed to the stub (empty for non-prepared calls).
 * @param mixed  $default Value to return when no fixture matches.
 *
 * @return mixed
 * A fixture's result may itself be a callable(string $sql, array $params),
 * for cases where the return value depends on mutable test state rather
 * than a fixed value decided at registration time; it is invoked to
 * produce the actual return value.
 */
function audit_test_db_result($fn, $sql, $params, $default) {
	$GLOBALS['__test_db_calls'][] = ['fn' => $fn, 'sql' => $sql, 'params' => $params];

	if (!empty($GLOBALS['__test_db_fixtures'][$fn])) {
		foreach (array_reverse($GLOBALS['__test_db_fixtures'][$fn]) as $fixture) {
			$matched = is_callable($fixture['match'])
				? $fixture['match']($sql, $params)
				: (strpos($sql, $fixture['match']) !== false);

			if ($matched) {
				return is_callable($fixture['result']) ? $fixture['result']($sql, $params) : $fixture['result'];
			}
		}
	}

	return $default;
}

if (!function_exists('db_execute')) {
	/**
	 * @param string $sql
	 * @param bool   $log
	 * @param mixed  $db_conn
	 *
	 * @return bool
	 */
	function db_execute($sql, $log = true, $db_conn = false) {
		// db_close() kills the connection it closes
		if ($sql === 'KILL CONNECTION CONNECTION_ID()' && is_object($db_conn)) {
			$db_conn->killed = true;
		}

		return audit_test_db_result('db_execute', $sql, [], true);
	}
}

if (!function_exists('db_execute_prepared')) {
	/**
	 * @param string $sql
	 * @param array  $params
	 *
	 * @return bool
	 */
	function db_execute_prepared($sql, $params = []) {
		$unmatched = new stdClass();
		$result    = audit_test_db_result('db_execute_prepared', $sql, $params, $unmatched);

		if ($result !== $unmatched) {
			return $result;
		}

		return audit_test_is_settings_write((string) $sql) ? audit_test_settings_update($sql, $params) : true;
	}
}

/**
 * Whether a statement is one of the settings writes audit_test_settings_update()
 * applies to the stubbed settings.
 *
 * @param string $sql The statement.
 *
 * @return bool
 */
function audit_test_is_settings_write(string $sql): bool {
	return (str_starts_with($sql, 'UPDATE settings') && str_contains($sql, 'AND value = ?'))
		|| (str_starts_with($sql, 'INSERT INTO settings') && str_contains($sql, 'GREATEST('));
}

/**
 * Applies a settings write to the stubbed settings: a compare-and-set
 * (SET value = ? WHERE name = ? AND value = ?), reporting through
 * db_affected_rows() whether it changed the row, or a monotonic epoch upsert
 * (VALUES (name, value) ... GREATEST), which keeps the larger value.
 *
 * @param string $sql    The statement.
 * @param array  $params Its parameters.
 *
 * @return bool
 */
function audit_test_settings_update($sql, array $params): bool {
	if (str_contains($sql, 'GREATEST(')) {
		[$name, $value] = $params;

		$GLOBALS['__test_config_options'][$name] = (string) max((int) ($GLOBALS['__test_config_options'][$name] ?? 0), (int) $value);

		return true;
	}

	if (count($params) === 3) {
		[$value, $name, $expected] = $params;
		$changed                   = ($GLOBALS['__test_config_options'][$name] ?? '') === $expected;

		if ($changed) {
			$GLOBALS['__test_config_options'][$name] = $value;
		}

		audit_test_set_affected_rows($changed ? 1 : 0);
	}

	return true;
}

if (!function_exists('db_fetch_assoc')) {
	/**
	 * @param string $sql
	 *
	 * @return array
	 */
	function db_fetch_assoc($sql) {
		return audit_test_db_result('db_fetch_assoc', $sql, [], []);
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	/**
	 * @param string $sql
	 * @param array  $params
	 *
	 * @return array
	 */
	function db_fetch_assoc_prepared($sql, $params = []) {
		return audit_test_db_result('db_fetch_assoc_prepared', $sql, $params, []);
	}
}

if (!function_exists('db_fetch_row')) {
	/**
	 * @param string $sql
	 *
	 * @return array
	 */
	function db_fetch_row($sql) {
		return audit_test_db_result('db_fetch_row', $sql, [], []);
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	/**
	 * @param string $sql
	 * @param array  $params
	 *
	 * @return array
	 */
	function db_fetch_row_prepared($sql, $params = []) {
		return audit_test_db_result('db_fetch_row_prepared', $sql, $params, []);
	}
}

if (!function_exists('db_fetch_cell')) {
	/**
	 * @param string $sql
	 *
	 * @return mixed
	 */
	function db_fetch_cell($sql) {
		// GET_LOCK() defaults to "acquired" so tests exercising the
		// off->on activation transition don't all need to stub it
		// individually; a test can still override with
		// audit_test_mock_db('db_fetch_cell', 'GET_LOCK', 0) to simulate
		// lock contention.
		$default = (stripos($sql, 'GET_LOCK') !== false) ? 1 : '';

		// Schema lookups answer from the db_table_exists() and db_column_exists() fixtures
		if (preg_match("/^SHOW TABLES LIKE '([^']+)'$/", $sql, $match)) {
			$table = str_replace('\\', '', $match[1]);

			return audit_test_db_result('db_table_exists', $table, [], true) ? $table : '';
		}

		if (preg_match("/^SHOW COLUMNS FROM `(\\w+)` LIKE '([^']+)'$/", $sql, $match)) {
			$column = str_replace('\\', '', $match[2]);

			return audit_test_db_result('db_column_exists', $match[1] . '|' . $column, [], true) ? $column : '';
		}

		return audit_test_db_result('db_fetch_cell', $sql, [], $default);
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	/**
	 * @param string $sql
	 * @param array  $params
	 *
	 * @return mixed
	 */
	function db_fetch_cell_prepared($sql, $params = []) {
		return audit_test_db_result('db_fetch_cell_prepared', $sql, $params, '');
	}
}

if (!function_exists('db_index_exists')) {
	/**
	 * @param string $table
	 * @param string $index
	 * @param bool   $type
	 * @param mixed  $cnn_id
	 *
	 * @return bool
	 */
	function db_index_exists($table, $index, $type = false, $cnn_id = false) {
		return audit_test_db_result('db_index_exists', $table . '|' . $index, [], false);
	}
}

if (!function_exists('db_add_index')) {
	/**
	 * @param string $table
	 * @param string $type
	 * @param string $name
	 * @param array  $columns
	 * @param bool   $unique
	 * @param mixed  $cnn_id
	 *
	 * @return bool
	 */
	function db_add_index($table, $type, $name, $columns, $unique = false, $cnn_id = false) {
		return audit_test_db_result('db_add_index', $table . '|' . $name . '|' . implode(',', (array) $columns), [], true);
	}
}

if (!function_exists('db_column_exists')) {
	/**
	 * @param string $table
	 * @param string $column
	 *
	 * @return bool
	 */
	function db_column_exists($table, $column) {
		return audit_test_db_result('db_column_exists', $table . '|' . $column, [], true);
	}
}

if (!function_exists('db_table_exists')) {
	/**
	 * @param string $table
	 *
	 * @return bool
	 */
	function db_table_exists($table) {
		return audit_test_db_result('db_table_exists', (string) $table, [], true);
	}
}

if (!function_exists('db_affected_rows')) {
	/**
	 * @return int
	 */
	function db_affected_rows() {
		return $GLOBALS['__test_db_affected_rows'] ?? 0;
	}
}

if (!function_exists('db_fetch_insert_id')) {
	/**
	 * @return int
	 */
	function db_fetch_insert_id() {
		return audit_test_db_result('db_fetch_insert_id', '', [], 0);
	}
}

/**
 * Sets the value the next db_affected_rows() call should return.
 *
 * @param int $rows Affected row count to report.
 *
 * @return void
 */
function audit_test_set_affected_rows($rows) {
	$GLOBALS['__test_db_affected_rows'] = $rows;
}

if (!function_exists('register_process')) {
	/**
	 * @param string $tasktype
	 * @param string $taskname
	 * @param int    $taskid
	 * @param int    $pid
	 * @param int    $timeout
	 *
	 * @return bool
	 */
	function register_process($tasktype, $taskname, $taskid, $pid, $timeout) {
		$GLOBALS['__test_processes']['registered'][] = [$tasktype, $taskname, $taskid, $pid, $timeout];

		$results = &$GLOBALS['__test_processes']['results'];
		$result  = count($results) > 1 ? array_shift($results) : $results[0];

		return is_callable($result) ? $result() : $result;
	}
}

$GLOBALS['__test_config_options'] = [];

/**
 * Sets a canned value for the next read_config_option() call with this name.
 *
 * @param string $name  Config option name.
 * @param mixed  $value Value read_config_option() should return for that name.
 *
 * @return void
 */
function audit_test_set_config_option($name, $value) {
	$GLOBALS['__test_config_options'][$name] = $value;
}

if (!function_exists('read_config_option')) {
	/**
	 * @param string $name
	 * @param bool   $force
	 *
	 * @return mixed
	 */
	function read_config_option($name, $force = false) {
		return $GLOBALS['__test_config_options'][$name] ?? '';
	}
}

if (!function_exists('set_config_option')) {
	/**
	 * @param string $name
	 * @param mixed  $value
	 *
	 * @return void
	 */
	function set_config_option($name, $value) {
		$GLOBALS['__test_config_options'][$name] = $value;
	}
}

if (!function_exists('html_escape')) {
	/**
	 * @param string $string
	 *
	 * @return string
	 */
	function html_escape($string) {
		return htmlspecialchars($string, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

if (!function_exists('__')) {
	// Mirrors Cacti's variadic __(): trailing args are sprintf substitutions,
	// with an optional domain in the final position that sprintf just ignores.
	/**
	 * @param mixed ...$args
	 *
	 * @return string
	 */
	function __(...$args) {
		return vsprintf((string) $args[0], array_slice($args, 1));
	}
}

if (!function_exists('__esc')) {
	/**
	 * @param string $text
	 * @param string $domain
	 *
	 * @return string
	 */
	function __esc($text, $domain = '') {
		return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
	}
}

$GLOBALS['__test_logs'] = [];

if (!function_exists('cacti_log')) {
	/**
	 * @param string $message
	 * @param bool   $also_print
	 * @param string $log_type
	 * @param int    $level
	 *
	 * @return void
	 */
	function cacti_log($message, $also_print = false, $log_type = '', $level = 0) {
		$GLOBALS['__test_logs'][]      = $message;
		$GLOBALS['__test_cacti_log'][] = (string) $message;
	}
}

if (!function_exists('cacti_sizeof')) {
	/**
	 * @param mixed $array
	 *
	 * @return int
	 */
	function cacti_sizeof($array) {
		return is_array($array) ? count($array) : 0;
	}
}

if (!function_exists('is_realm_allowed')) {
	/**
	 * @param string $realm
	 *
	 * @return bool
	 */
	function is_realm_allowed($realm, $check_user = false) {
		$GLOBALS['__test_realm_checks'][] = [$realm, $check_user];

		return $GLOBALS['__test_realms'][(int) $realm] ?? true;
	}
}

if (!function_exists('raise_message')) {
	/**
	 * @param string $id
	 * @param string $text
	 * @param int    $level
	 *
	 * @return void
	 */
	function raise_message($id, $text = '', $level = 0) {
	}
}

$GLOBALS['__test_request'] = [];

/**
 * Seeds the fake $_REQUEST-backed store read by get_request_var() et al.
 *
 * @param array $vars Request variables to seed.
 *
 * @return void
 */
function audit_test_set_request(array $vars) {
	$GLOBALS['__test_request'] = $vars;
}

if (!function_exists('get_request_var')) {
	/**
	 * @param string $name
	 *
	 * @return mixed
	 */
	function get_request_var($name) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('isset_request_var')) {
	function isset_request_var($name) {
		return isset($GLOBALS['__test_request'][$name]);
	}
}

if (!function_exists('get_nfilter_request_var')) {
	/**
	 * @param string $name
	 *
	 * @return mixed
	 */
	function get_nfilter_request_var($name) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('get_filter_request_var')) {
	/**
	 * @param string $name
	 *
	 * @return mixed
	 */
	function get_filter_request_var($name) {
		return $GLOBALS['__test_request'][$name] ?? '';
	}
}

if (!function_exists('form_input_validate')) {
	/**
	 * @param mixed  $value
	 * @param string $name
	 * @param string $regex
	 * @param bool   $optional
	 * @param string $error
	 *
	 * @return mixed
	 */
	function form_input_validate($value, $name, $regex, $optional, $error) {
		return $value;
	}
}

if (!function_exists('is_error_message')) {
	/**
	 * @return bool
	 */
	function is_error_message() {
		return false;
	}
}

if (!function_exists('sql_save')) {
	/**
	 * @param array  $array
	 * @param string $table
	 * @param string $key
	 *
	 * @return mixed
	 */
	function sql_save($array, $table, $key = 'id') {
		return isset($array['id']) ? $array['id'] : 1;
	}
}

if (!defined('CACTI_PATH_BASE')) {
	define('CACTI_PATH_BASE', $GLOBALS['config']['base_path']);
}

if (!defined('POLLER_ID')) {
	define('POLLER_ID', 1);
}

if (!defined('POLLER_VERBOSITY_LOW')) {
	define('POLLER_VERBOSITY_LOW', 2);
}

if (!defined('POLLER_VERBOSITY_MEDIUM')) {
	define('POLLER_VERBOSITY_MEDIUM', 3);
}

if (!defined('POLLER_VERBOSITY_DEBUG')) {
	define('POLLER_VERBOSITY_DEBUG', 5);
}

if (!defined('POLLER_VERBOSITY_NONE')) {
	define('POLLER_VERBOSITY_NONE', 6);
}

if (!defined('MESSAGE_LEVEL_ERROR')) {
	define('MESSAGE_LEVEL_ERROR', 1);
}

if (!function_exists('audit_test_read_source')) {
	/**
	 * @param string $relative_file
	 *
	 * @return string
	 */
	function audit_test_read_source($relative_file) {
		$path = realpath(CACTI_PATH_BASE . '/' . $relative_file);

		if ($path === false) {
			throw new RuntimeException("Unable to resolve required file: {$relative_file}");
		}

		$contents = file_get_contents($path);

		if ($contents === false) {
			throw new RuntimeException("Unable to read required file: {$relative_file}");
		}

		return $contents;
	}
}

if (!function_exists('get_client_addr')) {
	function get_client_addr(): string {
		return '192.0.2.10';
	}
}

if (!function_exists('sanitize_unserialize_selected_items')) {
	// Cacti core's validation (lib/functions.php): a serialized array of numeric ids, or false.
	function sanitize_unserialize_selected_items(string $items): array|false {
		if (!preg_match('/^a:[0-9]+:{/', $items)) {
			return false;
		}

		$items = unserialize($items, ['allowed_classes' => false]);

		return is_array($items) && array_filter($items, fn ($item) => !is_numeric($item)) === [] ? $items : false;
	}
}

// settings.php sanitizes the tab with the core function, so the guard is
// tested against the same code rather than a copy of it
require_once CACTI_PATH_BASE . '/tests/Helpers/SourceSlice.php';
cacti_fixture_source_function(CACTI_PATH_BASE . '/lib/functions.php', 'sanitize_search_string', 'AuditTestCore');

if (!function_exists('cacti_count')) {
	/**
	 * @param mixed $array
	 *
	 * @return int
	 */
	function cacti_count($array) {
		return is_countable($array) ? count($array) : 0;
	}
}

if (!function_exists('sanitize_search_string')) {
	/**
	 * @param string $string
	 *
	 * @return string
	 */
	function sanitize_search_string(string $string): string {
		return AuditTestCore\sanitize_search_string($string);
	}
}

/**
 * Thrown by the cacti_redirect() stand-in, which must not return.
 */
class AuditTestRedirect extends RuntimeException {
}

if (!function_exists('get_execution_user')) {
	/**
	 * Stand-in for the lib/functions.php account lookup.
	 *
	 * @return string
	 */
	function get_execution_user(): string {
		return $GLOBALS['__test_execution_user'] ?? 'cacti';
	}
}

if (!function_exists('cacti_redirect')) {
	/**
	 * @param string $path
	 * @param array  $params
	 *
	 * @return never
	 */
	function cacti_redirect(string $path, array $params = []): never {
		throw new AuditTestRedirect($path . '?' . http_build_query($params));
	}
}

if (!function_exists('cacti_object_hash')) {
	/**
	 * @param object $object
	 *
	 * @return string
	 */
	function cacti_object_hash($object) {
		// As lib/functions.php keys a connection
		return sprintf('%016x0000000000000000', spl_object_id($object));
	}
}

/**
 * Opens a stand-in connection the way db_connect_real() does: it fills the
 * session slot named for the device and records the details to reach it.
 *
 * @param string      $host     The device.
 * @param int         $port     The port.
 * @param string      $name     The database.
 * @param string|null $recorded The hostname db_connect_real() records, if it differs.
 *
 * @return stdClass
 */
function audit_test_open_connection($host = 'database', $port = 3306, $name = 'cacti', $recorded = null) {
	$connection = new stdClass();

	$GLOBALS['database_sessions']["$host:$port:$name"] = $connection;
	$GLOBALS['database_details'][cacti_object_hash($connection)] = [
		'database_conn'     => $connection,
		'database_hostname' => $recorded ?? $host,
		'database_username' => 'cactiuser',
		'database_password' => 'secret',
		'database_default'  => $name,
		'database_type'     => 'mysql',
		'database_port'     => $port,
		'database_persist'  => false,
	];

	return $connection;
}

if (!function_exists('db_connect_real')) {
	/**
	 * Records each connection attempt, and checks the schema on the default
	 * connection as the real function does.
	 *
	 * @return mixed
	 */
	function db_connect_real($device, $user, $pass, $db_name, $db_type = 'mysql', $port = 3306, $retries = 20,
		$db_ssl = false, $db_ssl_key = '', $db_ssl_cert = '', $db_ssl_ca = '', $db_ssl_capath = '',
		$db_ssl_verify_server_cert = true, $persist = false) {
		$GLOBALS['__test_connects'][] = [$device, $user, $pass, $db_name, $port, $persist];

		if (!empty($GLOBALS['__test_unreachable'])) {
			return false;
		}

		$connection = audit_test_open_connection($device, $port, $db_name);

		$GLOBALS['__test_schema_checked'][] = audit_test_default_connection() === $connection;

		return $connection;
	}
}

/**
 * The connection the db_* functions use when none is passed.
 *
 * @return mixed
 */
function audit_test_default_connection() {
	return $GLOBALS['database_sessions'][($GLOBALS['database_hostname'] ?? '') . ':' . ($GLOBALS['database_port'] ?? '') . ':' . ($GLOBALS['database_default'] ?? '')] ?? null;
}

// The real db_close(), so the finalizer meets the connection a rendered page leaves behind
if (!function_exists('db_close')) {
	cacti_fixture_source_function(CACTI_PATH_BASE . '/lib/database.php', 'db_close', '');
}

// db_close() follows a lost connection to the one that replaced it
if (!function_exists('db_current_connection')) {
	cacti_fixture_source_function(CACTI_PATH_BASE . '/lib/database.php', 'db_current_connection', '');
}

require_once CACTI_PATH_BASE . '/lib/audit.php';
