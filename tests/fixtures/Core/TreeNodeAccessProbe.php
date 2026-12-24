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
*/

/*
 * Runs the unchanged functions that read the tree view's "node" value for a
 * user who may view tree 4 and device 2, and prints what each one did.
 *
 *   php TreeNodeAccessProbe.php '{"mode":"parse|filter|path|title|item|pane_names|heading|content","node":"tbranch-21"}'
 */

namespace CactiTreeNodeAccessProbe;

if (PHP_SAPI !== 'cli') {
	http_response_code(404);

	exit;
}

require dirname(__DIR__, 2) . '/Helpers/RequestCoverage.php';
require dirname(__DIR__, 2) . '/Helpers/SourceSlice.php';
require dirname(__DIR__, 3) . '/include/global_constants.php';

$root     = dirname(__DIR__, 3);
$scenario = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);

// a walk that does not end fails soon
ini_set('memory_limit', '128M');

const SESS_USER_ID   = 'sess_user_id';
const CACTI_PATH_URL = '/cacti/';

$GLOBALS['probe'] = [
	'request'  => ['action' => 'tree', 'node' => $scenario['node'] ?? null] + ($scenario['request'] ?? []),
	'headers'  => [],
	'rendered' => [],
	'checks'   => 0,
	'reads'    => 0,
	'result'   => null,
];
$GLOBALS['names'] = [
	'graph_tree' => [1 => 'Other tree', 4 => 'Tree', 5 => 'Draft tree'],
	'host'       => [1 => 'Other device', 2 => 'Device'],
	'sites'      => [1 => 'Other site', 2 => 'Site'],
];
$GLOBALS['items'] = [
	3  => ['graph_tree_id' => 1, 'parent' => 0,  'host_id' => 1, 'site_id' => 0, 'title' => ''],
	5  => ['graph_tree_id' => 5, 'parent' => 0,  'host_id' => 2, 'site_id' => 0, 'title' => ''],
	20 => ['graph_tree_id' => 4, 'parent' => 0,  'host_id' => 0, 'site_id' => 0, 'title' => 'Empty branch'],
	21 => ['graph_tree_id' => 4, 'parent' => 0,  'host_id' => 0, 'site_id' => 0, 'title' => 'Branch'],
	22 => ['graph_tree_id' => 4, 'parent' => 21, 'host_id' => 2, 'site_id' => 0, 'title' => ''],
	23 => ['graph_tree_id' => 4, 'parent' => 21, 'host_id' => 1, 'site_id' => 0, 'title' => ''],
	30 => ['graph_tree_id' => 4, 'parent' => 21, 'host_id' => 0, 'site_id' => 2, 'title' => ''],
	31 => ['graph_tree_id' => 4, 'parent' => 20, 'host_id' => 0, 'site_id' => 1, 'title' => ''],
	32 => ['graph_tree_id' => 4, 'parent' => 0,  'host_id' => 0, 'site_id' => 1, 'title' => ''],
	40 => ['graph_tree_id' => 4, 'parent' => 41, 'host_id' => 0, 'site_id' => 0, 'title' => 'Loop'],
	41 => ['graph_tree_id' => 4, 'parent' => 40, 'host_id' => 0, 'site_id' => 0, 'title' => 'Loop'],
	50 => ['graph_tree_id' => 4, 'parent' => 51, 'host_id' => 0, 'site_id' => 0, 'title' => 'First'],
	51 => ['graph_tree_id' => 4, 'parent' => 50, 'host_id' => 0, 'site_id' => 0, 'title' => 'Second'],
	52 => ['graph_tree_id' => 4, 'parent' => 50, 'host_id' => 2, 'site_id' => 0, 'title' => ''],
];
$GLOBALS['navigation']  = ['graph_view.php:tree' => ['title' => 'Tree Mode', 'mapping' => '', 'level' => '0']];
$GLOBALS['item_rows']   = ['-1' => 'Default'];
$_SESSION               = [SESS_USER_ID => 5] + ($scenario['session'] ?? []);
$_SERVER['REQUEST_URI'] = '/cacti/graph_view.php?action=tree_content';

function is_tree_allowed(int $tree_id) : bool {
	$GLOBALS['probe']['checks']++;

	return $_SESSION[SESS_USER_ID] === 5 && ($tree_id === 4 || $tree_id === 5);
}

function is_device_allowed(int $device_id) : bool {
	return $device_id === 2;
}

function get_simple_graph_perms(int $user_id) : bool {
	return false;
}

/**
 * Device 1 is in site 1 and device 2 in site 2. The user may view device 2.
 */
function get_allowed_devices(string $sql_where, string $sql_order, string $sql_limit, int &$total_rows) : array {
	return preg_match('/\b2\b/', $sql_where) === 1 ? [['id' => 2]] : [];
}

function get_allowed_sites(string $sql_where = '', string $sql_order = 'name', string $sql_limit = '', int &$total_rows = 0, int $user_id = 0, int $site_id = 0) : array {
	return $site_id === 2 ? [['id' => 2, 'name' => 'Site']] : [];
}

function get_allowed_graph_templates_normalized(string $sql_where, string $sql_order, string $sql_limit, mixed &$total_rows) : array {
	return [];
}

function html_graph_order_filter_array() : array {
	return [];
}

function is_view_allowed(string $view) : bool {
	return true;
}

function isrv(string $name) : bool {
	return isset($GLOBALS['probe']['request'][$name]);
}

function ierv(string $name) : bool {
	return empty($GLOBALS['probe']['request'][$name]);
}

function grv(string $name, mixed $default = '') : mixed {
	return $GLOBALS['probe']['request'][$name] ?? $default;
}

function gnrv(string $name, mixed $default = '') : mixed {
	return grv($name, $default);
}

function gfrv(string $name) : mixed {
	return grv($name, 0);
}

function srv(string $name, mixed $value) : void {
	$GLOBALS['probe']['request'][$name] = $value;
}

/**
 * The database compares a text value by its leading number.
 *
 * @param array<int, mixed> $params
 */
function db_fetch_row_prepared(string $sql, array $params = []) : array {
	$id   = (int) $params[0];
	$item = $GLOBALS['items'][$id] ?? [];

	if ($item === [] || ($item['graph_tree_id'] === 5 && str_contains($sql, 'enabled'))) {
		return [];
	}

	return ['id' => $id] + $item;
}

/**
 * @param array<int, mixed> $params
 */
function db_fetch_assoc_prepared(string $sql, array $params = []) : array {
	if (str_contains($sql, 'FROM host')) {
		return array_map(static fn (int $site) : array => ['id' => $site, 'site_id' => $site], $params);
	}

	$rows = [];

	foreach ($GLOBALS['items'] as $id => $item) {
		$row  = ['id' => $id, 'local_graph_id' => 0] + $item;

		if (str_contains($sql, 'graph_tree_id IN (')) {
			if ($id === array_key_first($GLOBALS['items'])) {
				$GLOBALS['probe']['reads']++;
			}

			if (in_array($row['graph_tree_id'], $params, true)) {
				$rows[] = $row;
			}

			continue;
		}

		$kind = preg_match('/AND (local_graph_id|host_id|site_id) > 0/', $sql, $match) === 1 ? $match[1] : '';

		if ([$row['graph_tree_id'], $row['parent']] === $params && ($kind === '' ? $row['host_id'] === 0 : $row[$kind] > 0)) {
			$rows[] = $row;
		}
	}

	return $rows;
}

function array_rekey(array $rows, string $key, string $value) : array {
	return array_column($rows, $value, $key);
}

/**
 * @param array<int, mixed> $params
 */
function db_fetch_cell_prepared(string $sql, array $params = []) : mixed {
	$id = (int) $params[0];

	if (str_contains($sql, 'FROM graph_tree_items')) {
		return $GLOBALS['items'][$id]['graph_tree_id'] ?? null;
	}

	if (str_contains($sql, 'COUNT(*) FROM graph_tree')) {
		return $id === 5 ? 0 : 1;
	}

	if ($id === 5 && str_contains($sql, 'enabled')) {
		return null;
	}

	return $GLOBALS['names'][preg_match('/FROM (host|sites)\b/', $sql, $match) === 1 ? $match[1] : 'graph_tree'][$id] ?? null;
}

function grow_right_pane_tree(int $tree_id, int $leaf_id, string $host_group_data) : void {
	$GLOBALS['probe']['rendered'][] = [$tree_id, $leaf_id];
}

function header(string $header) : void {
	$GLOBALS['probe']['headers'][] = $header;
}

function cacti_sizeof(mixed $value) : int {
	return is_countable($value) ? count($value) : 0;
}

function cacti_count(mixed $value) : int {
	return cacti_sizeof($value);
}

function __(string $text, mixed ...$args) : string {
	return $args === [] ? $text : vsprintf($text, $args);
}

function kill_session_var(string $name) : void {
	unset($_SESSION[$name]);
}

function htmle(mixed $text) : string {
	return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');
}

function sanitize_uri(string $uri) : string {
	return $uri;
}

function read_user_setting(string $name, mixed $default = '') : mixed {
	return $default;
}

function get_current_page() : string {
	return 'graph_view.php';
}

function get_current_graph_start() : int {
	return 0;
}

function get_current_graph_end() : int {
	return 1;
}

function get_selected_theme() : string {
	return 'modern';
}

function api_plugin_hook_function(string $name, mixed $data = null) : mixed {
	return $data;
}

function resolve_navigation_variables(string $text) : string {
	return $text;
}

/**
 * The page filter keeps its values in the session and restores one that the request leaves out.
 */
function draw_tree_filter() : void {
	foreach (['node', 'hgd'] as $name) {
		if (isrv($name)) {
			$_SESSION['sess_tview_' . $name] = grv($name);
		} else {
			srv($name, $_SESSION['sess_tview_' . $name] ?? '');
		}
	}
}

function top_graph_header() : void {
}

function bottom_footer() : void {
}

$load = static function (string $file, string ...$functions) use ($root) : void {
	foreach ($functions as $function) {
		\cacti_fixture_source_function($root . '/lib/' . $file, $function, __NAMESPACE__);
	}
};

ob_start();

register_shutdown_function(static function () : void {
	ob_end_clean();

	print json_encode([
		'result'   => $GLOBALS['probe']['result'],
		'denied'   => in_array('Location: permission_denied.php', $GLOBALS['probe']['headers'], true),
		'rendered' => $GLOBALS['probe']['rendered'],
		'session'  => $_SESSION,
		'checks'   => $GLOBALS['probe']['checks'],
		'reads'    => $GLOBALS['probe']['reads'],
	], JSON_THROW_ON_ERROR) . "\n";
});

$load('functions.php', 'sanitize_search_string', 'parse_tree_node', 'validate_tree_node');

switch ($scenario['mode']) {
	case 'parse':
		$GLOBALS['probe']['result'] = [];

		foreach ($scenario['nodes'] as $node) {
			$GLOBALS['probe']['result'][] = [...array_values(parse_tree_node($node)), validate_tree_node($node)];
		}

		break;
	case 'filter':
		// the filter names its callbacks, which PHP looks up in the global namespace
		\cacti_fixture_source_function($root . '/lib/functions.php', 'sanitize_search_string', '');
		\cacti_fixture_source_function($root . '/lib/functions.php', 'parse_tree_node', '');
		\cacti_fixture_source_function($root . '/lib/functions.php', 'validate_tree_node', '');
		$load('html_tree.php', 'create_tree_filter');

		$fields = array_merge(...create_tree_filter()['rows']);

		$field  = $fields[$scenario['field'] ?? 'node'];

		$GLOBALS['probe']['result'] = array_map(static fn (mixed $value) : mixed => filter_var($value, $field['filter'], $field['filter_options']), $scenario['nodes']);

		break;
	case 'path':
		$load('html_tree.php', 'get_tree_path');

		$GLOBALS['probe']['result'] = get_tree_path();

		break;
	case 'title':
		$load('auth.php', 'get_tree_visible_branches', 'tree_visible_branches_cache', 'reset_tree_visible_branches', 'is_tree_branch_empty', 'is_tree_item_allowed');
		$load('functions.php', 'draw_navigation_text');

		$GLOBALS['probe']['result'] = draw_navigation_text('title');

		break;
	case 'item':
		$load('auth.php', 'get_tree_visible_branches', 'tree_visible_branches_cache', 'reset_tree_visible_branches', 'is_tree_branch_empty', 'is_tree_item_allowed');

		$GLOBALS['probe']['result'] = [];

		foreach ($scenario['users'] ?? [5] as $user_id) {
			$_SESSION[SESS_USER_ID] = $user_id;

			foreach ($scenario['ids'] as $id) {
				$GLOBALS['probe']['result'][] = is_tree_item_allowed($id);
			}
		}

		break;
	case 'item_after_change':
		$load('auth.php', 'get_tree_visible_branches', 'tree_visible_branches_cache', 'reset_tree_visible_branches', 'is_tree_branch_empty', 'is_tree_item_allowed');

		// the empty branch receives the permitted device, as a tree write would add it
		$GLOBALS['probe']['result'] = [is_tree_item_allowed(20)];
		$GLOBALS['items'][60]       = ['graph_tree_id' => 4, 'parent' => 20, 'host_id' => 2, 'site_id' => 0, 'title' => ''];
		reset_tree_visible_branches();
		$GLOBALS['probe']['result'][] = is_tree_item_allowed(20);

		break;
	case 'pane_names':
		$vars = [];

		foreach (['host', 'site'] as $name) {
			$vars += \cacti_fixture_source_block($root . '/lib/html_tree.php', __NAMESPACE__, '/^(\tif \([^\n]*gfrv\(\'' . $name . '_id\'\) > 0 && \$' . $name . '_name == [^\n]*\n.*?^\t\}\n)/ms', [$name . '_name' => '', 'total_rows' => 0]);
		}

		$GLOBALS['probe']['result'] = [$vars['host_name'], $vars['site_name']];

		break;
	case 'heading':
		$leaf = db_fetch_row_prepared('', [$scenario['id']]);
		$vars = \cacti_fixture_source_block($root . '/lib/html_tree.php', __NAMESPACE__, '/^(\tif \(\(\$leaf_type == \'site\' \|\|.*?^\t\}\n)/ms', ['leaf_id' => $scenario['id'], 'leaf' => $leaf, 'leaf_type' => 'host', 'leaf_names' => []]);

		$GLOBALS['probe']['result'] = $vars['leaf_names'];

		break;
	case 'content':
		$load('auth.php', 'get_tree_visible_branches', 'tree_visible_branches_cache', 'reset_tree_visible_branches', 'is_tree_branch_empty', 'is_tree_item_allowed');
		$load('html_tree.php', 'html_tree_get_content');

		html_tree_get_content();

		break;
	default:
		throw new \InvalidArgumentException('Unknown mode');
}
