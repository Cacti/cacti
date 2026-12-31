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
 * Bootstrap of tests/phpunit-rest-api.xml.  The REST API calls Cacti's global
 * helpers; the few the code under test reaches are stubbed here, so no
 * database is needed.  The stubs would shadow the real functions for other
 * suites, which is why these tests run in a process of their own.
 *
 * Settings come from $GLOBALS['rest_api_test_settings'] and database answers
 * from $GLOBALS['rest_api_test_db'].
 */

$cacti_root = dirname(__DIR__, 3);

require_once $cacti_root . '/include/vendor/autoload.php';

defined('CACTI_PATH_BASE') || define('CACTI_PATH_BASE', $cacti_root);
defined('CACTI_PATH_LIBRARY') || define('CACTI_PATH_LIBRARY', $cacti_root . '/lib');
defined('CACTI_VERSION') || define('CACTI_VERSION', trim((string) file_get_contents($cacti_root . '/include/cacti_version')));

require_once $cacti_root . '/include/global_constants.php';

$GLOBALS['rest_api_test_settings']     = [];
$GLOBALS['rest_api_test_db']           = [];
$GLOBALS['config']                    = ['base_path' => $cacti_root, 'url_path' => '/cacti/', 'proxy_headers' => false, 'cacti_version' => trim((string) file_get_contents($cacti_root . '/include/cacti_version')), 'library_path' => $cacti_root . '/lib'];
$GLOBALS['user_auth_realm_filenames'] = ['host.php' => 3, 'sites.php' => 3, 'graphs.php' => 5, 'graph_view.php' => 7, 'example.php' => 120, 'backups.php' => 130, 'rest_api_keys.php' => 140, 'restapi.php' => 141, 'data_sources.php' => 150, 'data_templates.php' => 151, 'plugins.php' => 101, 'rest_api_edit.php' => 163, 'tree.php' => 153, 'rest_api_admin.php' => 106];

if (!function_exists('__')) {
	function __(...$args) {
		$text = array_shift($args);

		if (count($args) && is_string(end($args)) && preg_match('/^[a-z_]+$/', end($args))) {
			array_pop($args);
		}

		return count($args) ? vsprintf($text, $args) : $text;
	}
}

if (!function_exists('read_config_option')) {
	function read_config_option($name, $force = false) {
		return $GLOBALS['rest_api_test_settings'][$name] ?? '';
	}
}

if (!function_exists('set_config_option')) {
	function set_config_option($name, $value) {
		$GLOBALS['rest_api_test_settings'][$name] = $value;
	}
}

if (!function_exists('cacti_is_https')) {
	function cacti_is_https() {
		return $GLOBALS['rest_api_test_https'] ?? false;
	}
}

if (!function_exists('get_current_page')) {
	function get_current_page($basename = true) {
		return $GLOBALS['rest_api_test_page'] ?? 'index.php';
	}
}

if (!function_exists('cacti_log')) {
	function cacti_log($message, $output = false, $environ = 'CMDPHP', $level = '') {
		$GLOBALS['rest_api_test_log'][] = $message;
	}
}

if (!function_exists('cacti_version_compare')) {
	function cacti_version_compare($version1, $version2, $operator = '>') {
		return version_compare($version1, $version2, $operator);
	}
}

if (!function_exists('raise_message')) {
	function raise_message($message_id, $message = '', $message_level = 0) {
		$GLOBALS['rest_api_test_calls'][] = ['raise_message', $message_id];
	}
}

if (!function_exists('cacti_sizeof')) {
	function cacti_sizeof($array) {
		return is_array($array) || $array instanceof Countable ? count($array) : 0;
	}
}

if (!function_exists('html_escape')) {
	function html_escape($string) {
		return htmlspecialchars((string) $string, ENT_QUOTES, 'UTF-8');
	}
}

if (!function_exists('__esc')) {
	function __esc(...$args) {
		return html_escape(__(...$args));
	}
}

// Core's Card API widgets live in lib/html.php; the tile helpers only need these two.
if (!function_exists('card_tiles')) {
	function card_tiles(array $tiles) : string {
		return '<card_tiles>' . json_encode($tiles);
	}
}

if (!function_exists('card_severity')) {
	function card_severity($severity) {
		return in_array($severity, ['up', 'warn', 'down'], true) ? $severity : 'none';
	}
}

if (!function_exists('rest_api_test_db_answer')) {
	/**
	 * Answer a stubbed query from $GLOBALS['rest_api_test_db'][$kind]: a fixed
	 * value, or a callable receiving the SQL and parameters.
	 *
	 * @param string $kind    cell, row or assoc.
	 * @param string $sql     SQL text.
	 * @param array  $params  Bound parameters.
	 * @param mixed  $default Value when nothing is configured.
	 *
	 * @return mixed
	 */
	function rest_api_test_db_answer(string $kind, string $sql, array $params, mixed $default) : mixed {
		$GLOBALS['rest_api_test_sql'][] = [$sql, $params];

		// Built-in plugin support: the backup plugin's table, for schema checks.
		if ($kind === 'assoc' && stripos($sql, 'information_schema.COLUMNS') !== false) {
			$rows = [];

			foreach (['id', 'filename', 'dirname', 'type', 'version', 'filesize', 'backup_date'] as $column) {
				$rows[] = ['t' => 'backups', 'c' => $column];
			}

			return $rows;
		}

		$answer = $GLOBALS['rest_api_test_db'][$kind] ?? $default;

		return is_callable($answer) ? $answer($sql, $params) : $answer;
	}
}

if (!function_exists('db_fetch_cell_prepared')) {
	function db_fetch_cell_prepared($sql, $params = [], $col_name = '', $log = true, $db_conn = false) {
		return rest_api_test_db_answer('cell', $sql, $params, false);
	}
}

if (!function_exists('db_fetch_cell')) {
	function db_fetch_cell($sql, $col_name = '', $log = true, $db_conn = false) {
		return rest_api_test_db_answer('cell', $sql, [], false);
	}
}

if (!function_exists('db_fetch_row_prepared')) {
	function db_fetch_row_prepared($sql, $params = [], $log = true, $db_conn = false) {
		return rest_api_test_db_answer('row', $sql, $params, []);
	}
}

if (!function_exists('db_fetch_assoc_prepared')) {
	function db_fetch_assoc_prepared($sql, $params = [], $log = true, $db_conn = false) {
		return rest_api_test_db_answer('assoc', $sql, $params, []);
	}
}

if (!function_exists('db_fetch_assoc')) {
	function db_fetch_assoc($sql, $log = true, $db_conn = false) {
		return rest_api_test_db_answer('assoc', $sql, [], []);
	}
}

if (!function_exists('db_execute_prepared')) {
	function db_execute_prepared($sql, $params = [], $log = true, $db_conn = false) {
		$GLOBALS['rest_api_test_sql'][] = [$sql, $params];

		return true;
	}
}

if (!function_exists('db_execute')) {
	function db_execute($sql, $log = true, $db_conn = false) {
		$GLOBALS['rest_api_test_sql'][] = [$sql, []];

		return true;
	}
}

if (!function_exists('db_table_exists')) {
	function db_table_exists($table, $log = true, $db_conn = false) {
		$exists = $GLOBALS['rest_api_test_tables'] ?? true;

		return is_callable($exists) ? $exists($table, $log) : (bool) $exists;
	}
}

if (!function_exists('db_update_table')) {
	function db_update_table($table, $data, $removecolumns = false, $log = true, $db_conn = false) {
		$GLOBALS['rest_api_test_calls'][] = ['db_update_table', $table];

		return $GLOBALS['rest_api_test_update_ok'] ?? true;
	}
}

if (!function_exists('api_plugin_db_table_create')) {
	function api_plugin_db_table_create($plugin, $table, $data) {
		$GLOBALS['rest_api_test_calls'][] = ['api_plugin_db_table_create', $table];
	}
}

if (!function_exists('api_plugin_register_hook')) {
	function api_plugin_register_hook($plugin, $hook, $function, $file, $enable = false) {
		$GLOBALS['rest_api_test_calls'][] = ['api_plugin_register_hook', $hook];
	}
}

if (!function_exists('api_plugin_register_realm')) {
	function api_plugin_register_realm($plugin, $file, $display, $admin = true) {
		$GLOBALS['rest_api_test_calls'][] = ['api_plugin_register_realm', $file, $admin];

		if (isset($GLOBALS['rest_api_test_register_realm'])) {
			($GLOBALS['rest_api_test_register_realm'])($file);
		}
	}
}

if (!function_exists('api_plugin_enable_hooks')) {
	function api_plugin_enable_hooks($plugin) {
		$GLOBALS['rest_api_test_calls'][] = ['api_plugin_enable_hooks', $plugin];
	}
}

if (!function_exists('db_column_exists')) {
	function db_column_exists($table, $column, $log = true, $db_conn = false) {
		return $table === 'host' && $column === 'current_errors' && !empty($GLOBALS['rest_api_test_errors']);
	}
}

if (!function_exists('api_plugin_is_enabled')) {
	function api_plugin_is_enabled($plugin) {
		return in_array($plugin, ['restapi', 'testplugin', 'backup'], true) || ($plugin === 'mcp' && !empty($GLOBALS['rest_api_test_mcp']));
	}
}

if (!function_exists('api_plugin_hook_function')) {
	function api_plugin_hook_function($name, $data = '') {
		if ($name !== 'restapi_resources') {
			return $data;
		}

		// One plugin resource on an allowed core table, published through the hook.
		return [
			'testplugin' => [
				'contract'  => REST_API_PLUGIN_CONTRACT,
				'tag'       => 'Test Plugin',
				'realm'     => ['example.php'],
				'resources' => [
					'boxes' => [
						'from'   => 'host AS h',
						'id'     => 'h.id',
						'fields' => [
							'id'   => ['sql' => 'h.id', 'type' => 'int'],
							'name' => ['sql' => 'h.description', 'type' => 'string'],
						],
					],
				],
			],
		];
	}
}

if (!function_exists('is_realm_allowed')) {
	function is_realm_allowed($realm, $user_id = 0) {
		return !in_array($realm, $GLOBALS['rest_api_test_denied_realms'] ?? [], true);
	}
}

if (!function_exists('get_simple_device_perms')) {
	function get_simple_device_perms($user) {
		return false;
	}
}

if (!function_exists('get_simple_graph_perms')) {
	function get_simple_graph_perms($user) {
		return false;
	}
}

if (!function_exists('get_policies')) {
	function get_policies($user) {
		return [];
	}
}

if (!function_exists('get_policy_where')) {
	function get_policy_where($graph_auth_method, $policies, $sql_where) {
		return $sql_where . ' AND rest_api_test_policy';
	}
}

if (!function_exists('get_allowed_trees')) {
	function get_allowed_trees($edit = false, $return_sql = false, $sql_where = '', $sql_order = 'name', $sql_limit = '', &$total_rows = 0, $user_id = 0) {
		$GLOBALS['rest_api_test_calls'][] = ['get_allowed_trees', $sql_order, $sql_limit];

		return $GLOBALS['rest_api_test_tree_sql'] ?? 'SELECT id FROM graph_tree';
	}
}

if (!function_exists('send_mail')) {
	function send_mail($to, $from, $subject, $body) {
		$GLOBALS['rest_api_test_mail'][] = [$to, $subject];

		return '';
	}
}

if (!function_exists('get_data_source_title')) {
	function get_data_source_title($local_data_id) {
		return 'Data Source ' . $local_data_id;
	}
}

if (!function_exists('db_fetch_insert_id')) {
	function db_fetch_insert_id($db_conn = false) {
		return $GLOBALS['rest_api_test_insert_id'] ?? 42;
	}
}

if (!function_exists('db_affected_rows')) {
	function db_affected_rows($db_conn = false) {
		$rows = $GLOBALS['rest_api_test_affected'] ?? 1;

		return is_array($rows) ? (int) array_shift($GLOBALS['rest_api_test_affected']) : $rows;
	}
}

if (!function_exists('exec_background')) {
	function exec_background($filename, $args = '', $redirect_args = '') {
		$GLOBALS['rest_api_test_calls'][] = ['exec_background', $filename, $args];
	}
}

if (!function_exists('cacti_escapeshellarg')) {
	function cacti_escapeshellarg($string, $quote = true) {
		return escapeshellarg((string) $string);
	}
}

if (!function_exists('register_process_start')) {
	function register_process_start($tasktype, $taskname, $taskid = 0, $timeout = 300) {
		$GLOBALS['rest_api_test_calls'][] = ['register_process_start', $tasktype, $taskname, $taskid, $timeout];

		$free = $GLOBALS['rest_api_test_registry'] ?? true;

		return is_array($free) ? (bool) array_shift($GLOBALS['rest_api_test_registry']) : (bool) $free;
	}
}

if (!function_exists('unregister_process')) {
	function unregister_process($tasktype, $taskname, $taskid = 0, $pid = -1) {
		$GLOBALS['rest_api_test_calls'][] = ['unregister_process', $tasktype, $taskname, $taskid];

		return true;
	}
}

if (!function_exists('cacti_process_still_running')) {
	function cacti_process_still_running($pid) {
		return $GLOBALS['rest_api_test_alive'] ?? true;
	}
}

$GLOBALS['graph_timespans'] = [GT_LAST_HALF_HOUR => 'Last Half Hour', GT_LAST_DAY => 'Last Day', GT_PREV_WEEK => 'Previous Week'];

$GLOBALS['graph_item_types'] = [
	GRAPH_ITEM_TYPE_COMMENT   => 'COMMENT',
	GRAPH_ITEM_TYPE_LINE1     => 'LINE1',
	GRAPH_ITEM_TYPE_LINE2     => 'LINE2',
	GRAPH_ITEM_TYPE_AREA      => 'AREA',
	GRAPH_ITEM_TYPE_STACK     => 'AREA:STACK',
	GRAPH_ITEM_TYPE_GPRINT    => 'GPRINT',
	GRAPH_ITEM_TYPE_LINESTACK => 'LINE:STACK',
];

$GLOBALS['consolidation_functions'] = [1 => 'AVERAGE', 2 => 'MIN', 3 => 'MAX', 4 => 'LAST'];

if (!function_exists('read_user_setting')) {
	function read_user_setting($name, $default = false, $force = false, $user = 0) {
		return $GLOBALS['rest_api_test_settings']['user:' . $name] ?? $default;
	}
}

if (!function_exists('rest_api_test_reset')) {
	/**
	 * Reset the stubs' state. Every test file calls this from beforeEach().
	 *
	 * @return void
	 */
	function rest_api_test_reset() : void {
		$GLOBALS['rest_api_test_settings'] = [
			'rest_api_key_reminder_days' => '14',
			'rest_api_page_size_default' => '50',
			'rest_api_page_size_max'     => '500',
			'rest_api_builtin_plugins'   => 'on',
		];
		$GLOBALS['rest_api_test_db']    = [];
		$GLOBALS['rest_api_test_log']   = [];
		$GLOBALS['rest_api_test_sql']   = [];
		$GLOBALS['rest_api_test_calls'] = [];
		$GLOBALS['rest_api_test_mail']  = [];

		unset($GLOBALS['rest_api_test_secret_key']);

		unset($GLOBALS['rest_api_test_tables'], $GLOBALS['rest_api_test_update_ok'], $GLOBALS['rest_api_test_tree_sql'], $GLOBALS['rest_api_test_denied_realms'], $GLOBALS['rest_api_test_affected'], $GLOBALS['rest_api_test_registry'], $GLOBALS['rest_api_test_alive'], $GLOBALS['rest_api_test_register_realm']);
	}
}

if (!function_exists('cacti_secret_key')) {
	function cacti_secret_key() {
		return $GLOBALS['rest_api_test_secret_key'] ?? str_repeat('k', 32);
	}
}

require_once $cacti_root . '/api/include/rest/loader.php';

foreach (['ui', 'cards', 'page_docs', 'page_keys', 'page_admin'] as $page) {
	require_once $cacti_root . '/api/include/rest/ui/' . $page . '.php';
}
