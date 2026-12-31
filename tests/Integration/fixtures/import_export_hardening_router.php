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
*/

/*
 * Live HTTP router and SQLite-backed Cacti runtime harness for the
 * import/export hardening end-to-end integration tests.
 *
 * Used in two ways:
 *   1. Directly as the PHP built-in server router (`php -S 127.0.0.1:<port>`),
 *      routing an explicit allowlist of real Cacti endpoints to the unchanged
 *      repository files with working directory set to the test staging dir.
 *   2. Included from the staged `include/auth.php` and `include/cli_check.php`
 *      shims with CACTI_IE_E2E_BOOTSTRAP_MODE defined ('web' or 'cli'), which
 *      loads the real Cacti libraries, CSRF middleware, and file-backed SQLite
 *      database layer without requiring MariaDB.
 */

if (!function_exists('cacti_ie_e2e_db')) {
	function cacti_ie_e2e_db() {
		static $pdo = null;

		if ($pdo === null) {
			$dbPath = getenv('CACTI_IE_E2E_DB');
			if ($dbPath === false || $dbPath === '') {
				throw new RuntimeException('CACTI_IE_E2E_DB is not set');
			}

			$pdo = new PDO('sqlite:' . $dbPath);
			$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
			$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
			$pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
			$pdo->exec('PRAGMA busy_timeout = 5000');

			$pdo->sqliteCreateFunction('IF', function ($cond, $a, $b) {
				return $cond ? $a : $b;
			}, 3);

			$pdo->sqliteCreateFunction('UNIX_TIMESTAMP', function ($value = null) {
				if ($value === null || $value === '') {
					return time();
				}

				$ts = strtotime((string) $value);
				return $ts === false ? 0 : $ts;
			});
		}

		return $pdo;
	}

	function cacti_ie_e2e_normalize_sql($sql) {
		$sql = str_replace('AS unsigned)', 'AS INTEGER)', $sql);
		$sql = preg_replace('/=\s*""/', "= ''", $sql);
		$sql = preg_replace('/!=\s*""/', "!= ''", $sql);
		$sql = preg_replace('/=\s*"on"/', "= 'on'", $sql);
		$sql = str_replace('IFNULL(host.location,"")', "IFNULL(host.location,'')", $sql);
		$sql = str_replace('WHERE style="CONSOLE"', "WHERE style='CONSOLE'", $sql);
		$sql = str_replace('AND enabled="on"', "AND enabled='on'", $sql);

		return $sql;
	}

	function cacti_ie_e2e_query($sql, $params = array()) {
		$statement = cacti_ie_e2e_db()->prepare(cacti_ie_e2e_normalize_sql($sql));
		$statement->execute(array_values($params));

		return $statement;
	}
}

if (!defined('CACTI_IE_E2E_BOOTSTRAP_MODE')) {
	if (PHP_SAPI !== 'cli-server') {
		http_response_code(404);
		exit;
	}

	$repoRoot = getenv('CACTI_IE_E2E_REPO');
	$stageDir = getenv('CACTI_IE_E2E_STAGE');

	if ($repoRoot === false || $stageDir === false || !is_dir($repoRoot) || !is_dir($stageDir)) {
		http_response_code(500);
		echo 'E2E environment not configured';
		exit;
	}

	$uriPath = parse_url(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH);

	$routes = array(
		'/templates_import.php' => $repoRoot . '/templates_import.php',
		'/package_import.php'   => $repoRoot . '/package_import.php',
		'/templates_export.php' => $repoRoot . '/templates_export.php',
		'/host.php'             => $repoRoot . '/host.php',
	);

	if (!isset($routes[$uriPath])) {
		http_response_code(404);
		echo 'Not Found';
		exit;
	}

	$_SERVER['PHP_SELF']        = $uriPath;
	$_SERVER['SCRIPT_NAME']     = $uriPath;
	$_SERVER['SCRIPT_FILENAME'] = $routes[$uriPath];

	chdir($stageDir);

	require $routes[$uriPath];
	exit;
}

/* ---- Shared web + CLI bootstrap (invoked from staged include/auth.php or include/cli_check.php) ---- */

if (defined('CACTI_IE_E2E_BOOTSTRAPPED')) {
	return;
}

define('CACTI_IE_E2E_BOOTSTRAPPED', true);

$repoRoot = getenv('CACTI_IE_E2E_REPO');
$stageDir = getenv('CACTI_IE_E2E_STAGE');
$isWeb    = (CACTI_IE_E2E_BOOTSTRAP_MODE === 'web');

if (!defined('CACTI_VERSION')) {
	$versionFile = $repoRoot . '/include/cacti_version';
	define('CACTI_VERSION', is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '1.2.32');
}

if (!defined('CACTI_CLI')) {
	define('CACTI_CLI', !$isWeb);
}

/* Database compatibility layer backed by the file-backed SQLite database. */
if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = array(), $col_name = '', $log = true, $db_conn = false) {
	$row = cacti_ie_e2e_query($sql, $params)->fetch(PDO::FETCH_NUM);
	if ($row === false) {
		return false;
	}

	return $row[0];
}

function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
	return db_fetch_cell_prepared($sql, array(), $col_name, $log, $db_conn);
}

function db_fetch_row_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	$row = cacti_ie_e2e_query($sql, $params)->fetch(PDO::FETCH_ASSOC);

	return $row === false ? array() : $row;
}

function db_fetch_row($sql, $log = true, $db_conn = false) {
	return db_fetch_row_prepared($sql, array(), $log, $db_conn);
}

function db_fetch_assoc_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	return cacti_ie_e2e_query($sql, $params)->fetchAll(PDO::FETCH_ASSOC);
}

function db_fetch_assoc($sql, $log = true, $db_conn = false) {
	return db_fetch_assoc_prepared($sql, array(), $log, $db_conn);
}

function db_execute_prepared($sql, $params = array(), $log = true, $db_conn = false) {
	cacti_ie_e2e_query($sql, $params);

	return true;
}

function db_execute($sql, $log = true, $db_conn = false) {
	return db_execute_prepared($sql, array(), $log, $db_conn);
}

function db_fetch_insert_id($db_conn = false) {
	return (int) cacti_ie_e2e_db()->lastInsertId();
}

function db_qstr($string, $db_conn = false) {
	return cacti_ie_e2e_db()->quote((string) $string);
}

function db_table_exists($table, $log = true, $db_conn = false) {
	$val = db_fetch_cell_prepared("SELECT name FROM sqlite_master WHERE type = 'table' AND name = ?", array($table));

	return $val !== false && $val !== '';
}

function db_column_exists($table, $column, $log = true, $db_conn = false) {
	if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
		return false;
	}

	$cols = cacti_ie_e2e_db()->query('PRAGMA table_info(`' . $table . '`)')->fetchAll(PDO::FETCH_ASSOC);
	foreach ($cols as $col) {
		if (isset($col['name']) && $col['name'] === $column) {
			return true;
		}
	}

	return false;
}

function db_get_table_column_types($table, $db_conn = false) {
	if (!preg_match('/^[A-Za-z0-9_]+$/', $table)) {
		return array();
	}

	$types = array();
	$cols  = cacti_ie_e2e_db()->query('PRAGMA table_info(`' . $table . '`)')->fetchAll(PDO::FETCH_ASSOC);
	foreach ($cols as $col) {
		$types[$col['name']] = array(
			'type'    => strtolower((string) $col['type']),
			'null'    => empty($col['notnull']) ? 'YES' : 'NO',
			'default' => $col['dflt_value'],
		);
	}

	return $types;
}

function db_begin_transaction($db_conn = false) {
	$pdo = cacti_ie_e2e_db();
	if ($pdo->inTransaction()) {
		return true;
	}

	return $pdo->beginTransaction();
}

function db_commit_transaction($db_conn = false) {
	$pdo = cacti_ie_e2e_db();
	if ($pdo->inTransaction()) {
		return $pdo->commit();
	}

	return true;
}

function db_rollback_transaction($db_conn = false) {
	$pdo = cacti_ie_e2e_db();
	if ($pdo->inTransaction()) {
		return $pdo->rollBack();
	}

	return true;
}

function db_close($db_conn = false) {
	return true;
}

function db_switch_remote_to_main() {
	return true;
}

function sql_save($array_items, $table_name, $key_cols = 'id', $autoinc = true, $db_conn = false) {
	if (!preg_match('/^[A-Za-z0-9_]+$/', $table_name)) {
		return false;
	}

	$known = db_get_table_column_types($table_name);
	$row   = array();
	foreach ($array_items as $col => $val) {
		if (isset($known[$col])) {
			$row[$col] = $val;
		}
	}

	if (is_array($key_cols)) {
		$cols         = array_keys($row);
		$placeholders = implode(', ', array_fill(0, count($cols), '?'));
		$quotedCols   = '`' . implode('`, `', $cols) . '`';
		cacti_ie_e2e_query('INSERT OR REPLACE INTO `' . $table_name . '` (' . $quotedCols . ') VALUES (' . $placeholders . ')', $row);

		return cacti_ie_e2e_db()->lastInsertId();
	}

	if (!empty($row['id']) && db_fetch_cell_prepared('SELECT id FROM `' . $table_name . '` WHERE id = ?', array($row['id']))) {
		$id = $row['id'];
		unset($row['id']);

		if (count($row) > 0) {
			$assignments = array();
			foreach (array_keys($row) as $col) {
				$assignments[] = '`' . $col . '` = ?';
			}

			cacti_ie_e2e_query(
				'UPDATE `' . $table_name . '` SET ' . implode(', ', $assignments) . ' WHERE id = ?',
				array_merge(array_values($row), array($id))
			);
		}

		return $id;
	}

	if (array_key_exists('id', $row) && ($row['id'] === '' || $row['id'] === 0 || $row['id'] === '0' || $row['id'] === null)) {
		unset($row['id']);
	}

	$cols         = array_keys($row);
	$placeholders = implode(', ', array_fill(0, count($cols), '?'));
	$quotedCols   = '`' . implode('`, `', $cols) . '`';
	cacti_ie_e2e_query('INSERT INTO `' . $table_name . '` (' . $quotedCols . ') VALUES (' . $placeholders . ')', $row);

	return cacti_ie_e2e_db()->lastInsertId();
}
}

/* Minimal i18n and plugin hook shims required before global_arrays.php / global_form.php. */
if (!function_exists('__')) {
	function __() {
		$args = func_get_args();
		if (count($args) === 0) {
			return '';
		}

		$text = (string) array_shift($args);
		if (count($args) > 0 && strpos($text, '%') !== false) {
			return vsprintf($text, $args);
		}

		return $text;
	}
}

if (!function_exists('__esc')) {
	function __esc() {
		return html_escape(call_user_func_array('__', func_get_args()));
	}
}

if (!function_exists('__n')) {
	function __n($singular, $plural, $number) {
		return ((int) $number === 1) ? $singular : $plural;
	}
}

if (!function_exists('__x')) {
	function __x($context, $text) {
		$args = array_slice(func_get_args(), 2);
		if (count($args) > 0 && strpos($text, '%') !== false) {
			return vsprintf($text, $args);
		}

		return $text;
	}
}

if (!function_exists('__esc_x')) {
	function __esc_x() {
		return html_escape(call_user_func_array('__x', func_get_args()));
	}
}

if (!function_exists('api_plugin_hook')) {
	function api_plugin_hook($name) {
		return;
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $parm = null) {
		return $parm;
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm) {
		return true;
	}
}

if (!function_exists('get_simple_device_perms')) {
	function get_simple_device_perms($user) {
		return true;
	}
}

if (!function_exists('get_auth_realms')) {
	function get_auth_realms($login = false) {
		return array();
	}
}

if (!function_exists('get_total_row_data')) {
	function get_total_row_data($user_id, $sql, $sql_params = array(), $class = '', $timeout = 86400) {
		return (int) db_fetch_cell_prepared($sql, $sql_params);
	}
}

if (is_file($repoRoot . '/include/vendor/autoload.php')) {
	require_once $repoRoot . '/include/vendor/autoload.php';
}

if (!class_exists('HTMLPurifier_Config')) {
	class HTMLPurifier_Config {
		public static function createDefault() {
			return new self();
		}

		public function set($key, $value) {
			return true;
		}
	}
}

if (!class_exists('HTMLPurifier')) {
	class HTMLPurifier {
		public function __construct($config = null) {
		}

		public function purify($html) {
			return htmlspecialchars((string) $html, ENT_QUOTES, 'UTF-8');
		}
	}
}

/* Global configuration matching real Cacti runtime expectations. */
$database_hostname = 'sqlite';
$database_port     = '0';
$database_default  = 'cacti';
$database_sessions = array(
	'sqlite:0:cacti' => cacti_ie_e2e_db(),
);

$no_session_write = array();

$config = array(
	'base_path'            => $stageDir,
	'library_path'         => $repoRoot . '/lib',
	'include_path'         => $repoRoot . '/include',
	'url_path'             => '/',
	'is_web'               => $isWeb,
	'cacti_server_os'      => 'unix',
	'poller_id'            => 1,
	'cacti_version'        => CACTI_VERSION,
	'cacti_db_version'     => CACTI_VERSION,
	'php_snmp_support'     => false,
	'config_options_array' => array(),
	'cacti_session_name'   => 'Cacti',
);

$GLOBALS['config']            = &$config;
$GLOBALS['database_hostname'] = &$database_hostname;
$GLOBALS['database_port']     = &$database_port;
$GLOBALS['database_default']  = &$database_default;
$GLOBALS['database_sessions'] = &$database_sessions;
$GLOBALS['no_session_write']  = &$no_session_write;

require_once $repoRoot . '/include/global_constants.php';
require_once $repoRoot . '/lib/headers_secure.php';
require_once $repoRoot . '/lib/functions.php';
require_once $repoRoot . '/lib/html.php';
require_once $repoRoot . '/lib/html_form.php';
require_once $repoRoot . '/lib/html_utility.php';
require_once $repoRoot . '/lib/variables.php';
require_once $repoRoot . '/lib/graph_template_input.php';

if ($isWeb) {
	$sessionDir = $stageDir . '/sessions';
	if (!is_dir($sessionDir)) {
		mkdir($sessionDir, 0700, true);
	}

	session_name('Cacti');
	session_save_path($sessionDir);
	ini_set('session.cookie_lifetime', '0');
	ini_set('session.cookie_path', '/');
	ini_set('session.cookie_secure', '1');
	ini_set('session.cookie_httponly', '1');
	ini_set('session.cookie_samesite', 'Strict');

	if (session_status() !== PHP_SESSION_ACTIVE) {
		session_start();
	}

	$_SESSION['sess_user_id'] = 1;

	/* Record raised session messages so tests can assert redirect error/info outcomes cleanly. */
	register_shutdown_function(function () use ($stageDir) {
		$messages = isset($_SESSION['sess_messages']) && is_array($_SESSION['sess_messages'])
			? $_SESSION['sess_messages']
			: array();
		file_put_contents($stageDir . '/last_messages.json', json_encode($messages));
	});
}

/* Load real Cacti global arrays and form schemas after helpers and DB are ready. */
require_once $repoRoot . '/include/global_arrays.php';
require_once $repoRoot . '/include/global_form.php';

/* Load real CSRF protection for live HTTP requests (runs csrf_startup, csrf_ob_handler, and csrf_check). */
if ($isWeb) {
	require_once $repoRoot . '/include/csrf.php';
}
